<?php

namespace App\Domains\Sources\Adapters;

use App\Domains\Entities\Services\TextNormalizer;
use App\Domains\Sources\Contracts\CandidateOpinion;
use App\Domains\Sources\Contracts\CrawlCursor;
use App\Domains\Sources\Contracts\DiscoveryBatch;
use App\Domains\Sources\Contracts\FetchedDocument;
use App\Domains\Sources\Contracts\SourceAdapter;
use App\Domains\Sources\Contracts\SourceDocumentRef;
use App\Domains\Sources\Contracts\SourceHealth;
use App\Domains\Sources\Exceptions\RateLimitExceededException;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

abstract class AbstractHttpSourceAdapter implements SourceAdapter
{
    /**
     * Return the public URL used to check source availability.
     */
    abstract protected function preflightUrl(): string;

    /**
     * Return query parameters required by the preflight endpoint.
     *
     * @return array<string, scalar>
     */
    protected function preflightQuery(): array
    {
        return [];
    }

    public function preflight(): SourceHealth
    {
        $startedAt = microtime(true);

        try {
            $response = $this->preflightRequest($this->preflightUrl(), $this->preflightQuery());
            $responseTimeMs = (int) round((microtime(true) - $startedAt) * 1000);

            return match (true) {
                $response->status() === 401 || $response->status() === 403 => SourceHealth::policyDisabled(
                    'Source access is not available without authentication or an allowed public request.',
                    ['http_status' => $response->status()]
                ),
                $response->status() === 429 => SourceHealth::quotaLimited(
                    'Source rate limit was reached during preflight.',
                    ['http_status' => $response->status()]
                ),
                $response->successful() => SourceHealth::healthy(
                    'Source preflight passed successfully.',
                    $responseTimeMs,
                    ['http_status' => $response->status()]
                ),
                default => SourceHealth::degraded(
                    "Source returned HTTP status {$response->status()} during preflight.",
                    $responseTimeMs,
                    ['http_status' => $response->status()]
                ),
            };
        } catch (RateLimitExceededException $exception) {
            // Our own throttle (FlareSolverr slot busy or cooling down), not the source's
            // verdict: report nothing rather than blocking a source that may be fine.
            throw $exception;
        } catch (Throwable $exception) {
            return SourceHealth::blocked(
                'Source preflight failed: '.$exception->getMessage(),
                (int) round((microtime(true) - $startedAt) * 1000),
                ['exception' => $exception::class]
            );
        }
    }

    /**
     * Adapters facing an anti-bot challenge or client-side-only rendering
     * (Cloudflare "Just a moment…", Next.js empty SSR, etc.) override this to
     * route request() through FlareSolverr instead of a plain HTTP GET.
     */
    protected function usesChallengeSolver(): bool
    {
        return false;
    }

    protected function renderWaitSeconds(string $url): int
    {
        return 0;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function preflightRequest(string $url, array $query = []): Response
    {
        return $this->request($url, $query, maxTimeoutMs: 75000);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function request(string $url, array $query = [], ?int $maxTimeoutMs = null): Response
    {
        $flareSolverrUrl = (string) config('services.flaresolverr.url', '');

        if ($this->usesChallengeSolver() && $flareSolverrUrl !== '') {
            return $this->requestViaFlareSolverr($url, $query, $flareSolverrUrl, $maxTimeoutMs);
        }

        $pendingRequest = Http::timeout(15)->withHeaders([
            'User-Agent' => 'SuaraNetijen/1.0 (+https://suaranetijen.id/sources)',
        ]);

        // Illuminate\Http\Client\PendingRequest::get() only omits Guzzle's
        // 'query' request option when called with a single argument
        // (func_num_args() === 1) — passing $query explicitly, even as an
        // empty array, sets 'query' => [] and Guzzle replaces the URL's own
        // query string with nothing. Every adapter builds its paginated URLs
        // by appending ?page=/?paged=/etc. directly onto $url with no
        // $query array (pageUrl(), offsetUrl(), and every adapter's own
        // ad-hoc pagination), so this silently discarded every page/cursor
        // parameter and re-fetched page 1 forever until it was caught here.
        return $query === [] ? $pendingRequest->get($url) : $pendingRequest->get($url, $query);
    }

    /**
     * Fetch $url through a FlareSolverr sidecar, which loads it in a real
     * (undetected) browser and returns the fully rendered/challenge-solved
     * page. Wrapped back into a plain Response so callers of request() need
     * no changes: FlareSolverr's own HTTP status is always 200 (a JSON
     * envelope) — the target page's real status/body live in solution.*.
     *
     * Reuses one FlareSolverr browser session per target host instead of
     * issuing a bare 'request.get' every call: solving a Cloudflare
     * challenge from scratch on every single fetch is what made a
     * high-volume source (hundreds of thread fetches per crawl cycle) time
     * out most of the time under load, even with capacity to spare — a
     * session's clearance cookies cover every subsequent request until it
     * expires.
     *
     * @param  array<string, mixed>  $query
     */
    private function requestViaFlareSolverr(string $url, array $query, string $flareSolverrUrl, ?int $maxTimeoutMs): Response
    {
        $targetUrl = $query === [] ? $url : $url.(str_contains($url, '?') ? '&' : '?').http_build_query($query);
        $maxTimeout = $maxTimeoutMs ?? (int) config('services.flaresolverr.max_timeout_ms', 45000);

        $this->assertFlareSolverrNotCoolingDown();

        $envelope = $this->withFlareSolverrSlot(function (int $slot) use ($flareSolverrUrl, $targetUrl, $maxTimeout): Response {
            $sessionId = $this->flareSolverrSessionId($slot);

            $this->ensureFlareSolverrSession($flareSolverrUrl, $sessionId);
            $envelope = $this->postFlareSolverrRequest($flareSolverrUrl, $targetUrl, $sessionId, $maxTimeout);

            if ($this->flareSolverrSessionMissing($envelope)) {
                $this->ensureFlareSolverrSession($flareSolverrUrl, $sessionId, forceRecreate: true);
                $envelope = $this->postFlareSolverrRequest($flareSolverrUrl, $targetUrl, $sessionId, $maxTimeout);
            }

            if ($this->flareSolverrReportedError($envelope)) {
                $this->recoverFromFlareSolverrError($flareSolverrUrl, $sessionId);
            } elseif (! $envelope->successful() || $envelope->json('status') !== 'ok'
                || ! is_int($envelope->json('solution.status')) || ! is_string($envelope->json('solution.response'))) {
                throw new RuntimeException('FlareSolverr did not confirm request completion.');
            }

            return $envelope;
        }, $maxTimeout);

        $solution = (array) $envelope->json('solution', []);

        return new Response(new Psr7Response(
            (int) ($solution['status'] ?? 502),
            [],
            (string) ($solution['response'] ?? '')
        ));
    }

    /**
     * FlareSolverr answered with an error ("tab crashed", "Error solving the challenge. Timeout
     * after 45.0 seconds."), so its session browser may still be busy. Destroying the session
     * quits that browser; only once FlareSolverr confirms it does the slot reopen. A failed
     * destroy throws and leaves the slot quarantined (docs/16). Treating every error reply as
     * unconfirmed instead quarantined both worker slots within 30 minutes of a reset on routine
     * SerayaMotor challenge timeouts (2 Nov 2026), silencing every FlareSolverr source.
     *
     * After a tab crash the container is out of memory and retrying at once only crashes the next
     * tab (measured: 32 of 32 requests in 90s on a 1GB worker), so the container also refuses new
     * requests for a while; jobs bounce back with a delay, which does not spend their retry budget.
     */
    private function recoverFromFlareSolverrError(string $flareSolverrUrl, string $sessionId): void
    {
        $this->flareSolverrCommand($flareSolverrUrl, ['cmd' => 'sessions.destroy', 'session' => $sessionId]);
        Cache::forget('flaresolverr:session:'.$this->flareSolverrInstanceId().':'.$sessionId);

        $cooldown = max(1, (int) config('services.flaresolverr.crash_cooldown_seconds', 60));
        Cache::put('flaresolverr:cooldown:'.$this->flareSolverrInstanceId(), now()->addSeconds($cooldown)->getTimestamp(), $cooldown);
    }

    private function assertFlareSolverrNotCoolingDown(): void
    {
        $until = Cache::get('flaresolverr:cooldown:'.$this->flareSolverrInstanceId());

        if (is_int($until) && $until > now()->getTimestamp()) {
            throw new RateLimitExceededException('flaresolverr', $until - now()->getTimestamp());
        }
    }

    private function flareSolverrReportedError(Response $envelope): bool
    {
        return $envelope->json('status') === 'error' && is_string($envelope->json('message'));
    }

    /**
     * Cap how many pages this container's FlareSolverr renders at once.
     *
     * Every request is a Chromium tab (hundreds of MB for a Next.js page). With six crawl
     * processes on a 2GB container, every tab crashed ("tab crashed", 40-100 requests a minute,
     * 100% failing) and the retries of the failed jobs kept the pressure on, so nothing was
     * ever fetched. A slot is a Cache::lock per container (hostname), since every worker runs
     * its own FlareSolverr while the cache is shared. When no slot frees up in time the job is
     * bounced like a source rate limit instead of piling more tabs on the browser.
     *
     * @template T
     *
     * @param  \Closure(int): T  $callback
     * @return T
     */
    private function withFlareSolverrSlot(\Closure $callback, int $maxTimeoutMs): mixed
    {
        $slots = max(1, (int) config('services.flaresolverr.max_concurrent', 1));
        $waitSeconds = max(0, (int) config('services.flaresolverr.slot_wait_seconds', 20));
        $holdSeconds = (int) ceil($maxTimeoutMs / 1000) * 2 + 120;
        $deadline = microtime(true) + $waitSeconds;

        do {
            for ($slot = 0; $slot < $slots; $slot++) {
                $instance = $this->flareSolverrInstanceId();
                $lock = Cache::lock('flaresolverr:slot:'.$instance.':'.$slot, $holdSeconds);

                if ($lock->get()) {
                    try {
                        $this->assertFlareSolverrNotCoolingDown();
                        $inFlightKey = 'flaresolverr:in-flight:'.$instance.':'.$slot;
                        if (Cache::has($inFlightKey)) {
                            throw new RateLimitExceededException('flaresolverr', 60);
                        }
                        if (! Cache::forever($inFlightKey, true)) {
                            throw new RateLimitExceededException('flaresolverr', 60);
                        }

                        try {
                            $result = $callback($slot);
                        } catch (Throwable $exception) {
                            Cache::forget('flaresolverr:session:'.$instance.':'.$this->flareSolverrSessionId($slot));
                            Log::warning('FlareSolverr slot quarantined; restart the sidecar before clearing its in-flight marker.', [
                                'instance' => $instance,
                                'slot' => $slot,
                                'exception' => $exception::class,
                            ]);

                            throw new RateLimitExceededException('flaresolverr', 60);
                        }

                        Cache::forget($inFlightKey);

                        return $result;
                    } finally {
                        $lock->release();
                    }
                }
            }

            usleep(250_000);
        } while (microtime(true) < $deadline);

        throw new RateLimitExceededException('flaresolverr', max(5, $waitSeconds));
    }

    /**
     * One browser session per slot, not per host: a session is a resident Chromium, and three
     * of them (one per crawled host) already filled a 1GB container before any tab opened.
     * A slot is held by one request at a time, so a session is never shared concurrently.
     */
    private function flareSolverrSessionId(int $slot): string
    {
        return 'src-slot'.$slot;
    }

    private function flareSolverrInstanceId(): string
    {
        return (string) (config('services.flaresolverr.instance_id') ?: gethostname());
    }

    /**
     * Rotate under the slot lock, and record readiness only after acknowledged creation.
     * Failed destruction must never be followed by creation of another resident browser.
     */
    private function ensureFlareSolverrSession(string $flareSolverrUrl, string $sessionId, bool $forceRecreate = false): void
    {
        $cacheKey = 'flaresolverr:session:'.$this->flareSolverrInstanceId().':'.$sessionId;
        $expiresAt = now()->addMinutes(max(1, (int) config('services.flaresolverr.session_ttl_minutes', 15)));

        if ($forceRecreate) {
            $this->flareSolverrCommand($flareSolverrUrl, ['cmd' => 'sessions.create', 'session' => $sessionId]);
            Cache::put($cacheKey, true, $expiresAt);

            return;
        }

        if (Cache::has($cacheKey)) {
            return;
        }

        $this->flareSolverrCommand($flareSolverrUrl, ['cmd' => 'sessions.destroy', 'session' => $sessionId]);
        $this->flareSolverrCommand($flareSolverrUrl, ['cmd' => 'sessions.create', 'session' => $sessionId]);
        Cache::put($cacheKey, true, $expiresAt);
    }

    /**
     * @param  array<string, string>  $payload
     */
    private function flareSolverrCommand(string $flareSolverrUrl, array $payload): void
    {
        $response = Http::timeout(30)->post(rtrim($flareSolverrUrl, '/').'/v1', $payload);
        if ($payload['cmd'] === 'sessions.destroy' && $this->flareSolverrSessionMissing($response)) {
            return;
        }
        if (! $response->successful() || $response->json('status') !== 'ok') {
            throw new RuntimeException('FlareSolverr did not confirm '.$payload['cmd'].'.');
        }
    }

    private function postFlareSolverrRequest(string $flareSolverrUrl, string $targetUrl, string $sessionId, int $maxTimeout): Response
    {
        return Http::timeout(90)->post(rtrim($flareSolverrUrl, '/').'/v1', [
            'cmd' => 'request.get',
            'url' => $targetUrl,
            'session' => $sessionId,
            'maxTimeout' => $maxTimeout,
            'waitInSeconds' => $this->renderWaitSeconds($targetUrl),
        ]);
    }

    private function flareSolverrSessionMissing(Response $envelope): bool
    {
        return $envelope->json('status') === 'error'
            && preg_match('/^(?:Error: )?(?:The |This )?session (?:does not|doesn\x27t) exist\.?$/i', trim((string) $envelope->json('message'))) === 1;
    }

    protected function fetchHttpDocument(SourceDocumentRef $ref): FetchedDocument
    {
        if ($ref->canonicalUrl === null) {
            throw new RuntimeException("Source document [{$ref->externalId}] has no canonical URL.");
        }

        $response = $this->request($ref->canonicalUrl);
        $response->throw();

        return new FetchedDocument(
            ref: $ref,
            rawPayload: $response->body(),
            contentType: $response->header('Content-Type') ?: 'text/html',
            fetchedAt: CarbonImmutable::now()
        );
    }

    /**
     * @param  list<string>  $selectors
     * @param  list<string>  $excludedTerms
     * @param  array<string, mixed>  $metadata
     * @return list<CandidateOpinion>
     */
    protected function extractHtmlOpinions(
        FetchedDocument $document,
        array $selectors,
        array $excludedTerms = [],
        array $metadata = []
    ): array {
        $dom = $this->loadHtml($document->rawPayload);
        if ($dom === null) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $nodes = $this->firstMatchingNodes($xpath, $selectors);
        $opinions = [];
        $contentHashes = [];

        foreach ($nodes as $index => $node) {
            $text = $this->cleanNodeText($xpath, $node);
            $normalizedText = TextNormalizer::normalize($text);

            if ($normalizedText === '' || $this->containsExcludedTerm($normalizedText, $excludedTerms)) {
                continue;
            }

            // A single whitespace-free token is never genuine opinion prose
            // — it's the shape of a username, handle, or short activity
            // notice a selector picked up alongside real post bodies
            // (confirmed live on Kaskus's CSS-module-classed frontend, where
            // the same component renders both). Data minimization requires
            // never storing third-party usernames; this is a last-resort
            // guard on top of each adapter's own selector precision.
            if (! str_contains(trim($text), ' ')) {
                continue;
            }

            $contentHash = hash('sha256', $normalizedText);
            if (isset($contentHashes[$contentHash])) {
                continue;
            }

            $contentHashes[$contentHash] = true;
            $itemId = $this->nodeIdentifier($node) ?? "{$document->ref->externalId}-{$index}";

            $opinions[] = new CandidateOpinion(
                sourceKey: $document->ref->sourceKey,
                externalItemId: $itemId,
                externalDocumentId: $document->ref->externalId,
                canonicalUrl: $document->ref->canonicalUrl,
                publishedAt: $document->ref->publishedAt,
                text: $text,
                contentHash: $contentHash,
                metadata: $metadata
            );
        }

        return $opinions;
    }

    /**
     * @param  list<string>  $selectors
     * @return list<DOMNode>
     */
    protected function firstMatchingNodes(DOMXPath $xpath, array $selectors): array
    {
        foreach ($selectors as $selector) {
            $matches = $xpath->query($selector);
            if ($matches === false || $matches->length === 0) {
                continue;
            }

            $nodes = [];
            foreach ($matches as $node) {
                if ($node instanceof DOMNode) {
                    $nodes[] = $node;
                }
            }

            if ($nodes !== []) {
                return $nodes;
            }
        }

        return [];
    }

    protected function cleanNodeText(DOMXPath $xpath, DOMNode $node): string
    {
        $removable = $xpath->query(
            './/blockquote | .//script | .//style | .//nav | .//form | .//header | .//footer | '
            .'.//*[contains(@class, "quote")] | .//*[contains(@class, "signature")] | '
            .'.//*[contains(@class, "promo")] | .//*[contains(@class, "advert")] | '
            .'.//*[contains(@class, "navigation")] | .//*[contains(@id, "signature")] | '
            .'.//*[contains(@class, "disclaim")]'
        );

        if ($removable !== false) {
            foreach (iterator_to_array($removable) as $child) {
                if ($child instanceof DOMNode && $child->parentNode !== null) {
                    $child->parentNode->removeChild($child);
                }
            }
        }

        return trim((string) preg_replace('/\s+/u', ' ', $node->textContent ?? ''));
    }

    /**
     * @param  list<string>  $excludedTerms
     */
    protected function containsExcludedTerm(string $normalizedText, array $excludedTerms): bool
    {
        foreach ($excludedTerms as $term) {
            $normalizedTerm = TextNormalizer::normalize($term);
            if ($normalizedTerm !== '' && str_contains(" {$normalizedText} ", " {$normalizedTerm} ")) {
                return true;
            }
        }

        return false;
    }

    protected function nodeIdentifier(DOMNode $node): ?string
    {
        if (! $node instanceof DOMElement || ! $node->hasAttributes()) {
            return null;
        }

        foreach (['data-post-id', 'data-id', 'id'] as $attribute) {
            $value = trim($node->getAttribute($attribute));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * One page of a WordPress feed archive, shared by the feed-based adapters.
     *
     * Archives paginate with ?paged=N (page= is silently ignored) and answer 404 past the
     * last page. That means "end of feed", not an outage: wrap back to page 1 so newly
     * posted articles are picked up, instead of failing on the same page every cycle. A 404
     * on page 1 is still a real failure.
     */
    protected function discoverWordPressFeed(CrawlCursor $cursor, string $defaultFeedUrl): DiscoveryBatch
    {
        $page = max(1, (int) ($cursor->metadata['page'] ?? 1));
        $feedUrl = (string) ($cursor->metadata['feed_url'] ?? $defaultFeedUrl);
        $url = $page > 1
            ? $feedUrl.(str_contains($feedUrl, '?') ? '&' : '?').'paged='.$page
            : $feedUrl;
        $response = $this->request($url);

        $endOfFeed = $page > 1 && $response->status() === 404;
        if (! $endOfFeed) {
            $response->throw();
        }

        $documents = $endOfFeed ? [] : $this->parseFeedDocuments($response->body(), $cursor->sourceKey);
        $nextPage = $documents === [] && $page > 1 ? 1 : $page + 1;
        $lastExternalId = $documents !== [] ? end($documents)->externalId : $cursor->lastExternalId;
        $hasMore = $documents !== [];

        // New posts only appear on page 1, and an archive walk takes days to come back to it.
        if ($page > 1 && $hasMore) {
            $head = $this->request($feedUrl);
            $head->throw();
            $byId = [];
            foreach ([...$this->parseFeedDocuments($head->body(), $cursor->sourceKey), ...$documents] as $document) {
                $byId[$document->externalId] = $document;
            }
            $documents = array_values($byId);
        }

        return new DiscoveryBatch(
            documents: $documents,
            nextCursor: new CrawlCursor(
                sourceKey: $cursor->sourceKey,
                cursorKey: $cursor->cursorKey,
                cursorValue: 'page_'.$nextPage,
                lastExternalId: $lastExternalId,
                lastCrawledAt: now()->toImmutable(),
                metadata: ['page' => $nextPage, 'feed_url' => $feedUrl]
            ),
            hasMore: $hasMore
        );
    }

    /**
     * @return list<SourceDocumentRef>
     */
    protected function parseFeedDocuments(string $payload, string $sourceKey): array
    {
        $dom = $this->loadXml($payload);
        if ($dom === null) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $items = $xpath->query('//item | //entry');
        if ($items === false) {
            return [];
        }

        $documents = [];
        $seen = [];
        foreach ($items as $item) {
            if (! $item instanceof DOMNode) {
                continue;
            }

            $title = $this->childText($xpath, $item, 'title');
            $link = $this->childText($xpath, $item, 'link');
            $guid = $this->childText($xpath, $item, 'guid') ?? $this->childText($xpath, $item, 'id');
            $url = $link !== null && filter_var($link, FILTER_VALIDATE_URL) !== false ? $link : $guid;

            if ($url === null || $url === '') {
                continue;
            }

            $externalId = $guid ?: $this->externalIdFromUrl($url);
            if ($externalId === null || isset($seen[$externalId])) {
                continue;
            }

            $seen[$externalId] = true;
            $documents[] = new SourceDocumentRef(
                sourceKey: $sourceKey,
                externalId: $externalId,
                canonicalUrl: $url,
                title: $title !== null ? trim($title) : null,
                publishedAt: $this->parseDate(
                    $this->childText($xpath, $item, 'pubDate')
                    ?? $this->childText($xpath, $item, 'published')
                    ?? $this->childText($xpath, $item, 'updated')
                )
            );
        }

        return $documents;
    }

    /**
     * @return list<SourceDocumentRef>
     */
    protected function parseHtmlDocumentLinks(
        string $payload,
        string $sourceKey,
        string $baseUrl,
        string $hrefPattern
    ): array {
        $dom = $this->loadHtml($payload);
        if ($dom === null) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $links = $xpath->query('//a[@href]');
        if ($links === false) {
            return [];
        }

        $documents = [];
        $seen = [];
        foreach ($links as $link) {
            if (! $link instanceof DOMNode) {
                continue;
            }

            $href = trim((string) $link->attributes?->getNamedItem('href')?->nodeValue);
            if ($href === '' || preg_match($hrefPattern, $href) !== 1) {
                continue;
            }

            $url = $this->absoluteUrl($href, $baseUrl);
            $externalId = $this->externalIdFromUrl($url);
            if ($externalId === null || isset($seen[$externalId])) {
                continue;
            }

            $seen[$externalId] = true;
            $title = trim((string) preg_replace('/\s+/u', ' ', $link->textContent ?? ''));
            $documents[] = new SourceDocumentRef(
                sourceKey: $sourceKey,
                externalId: $externalId,
                canonicalUrl: $url,
                title: $title !== '' ? $title : null
            );
        }

        return $documents;
    }

    protected function childText(DOMXPath $xpath, DOMNode $parent, string $name): ?string
    {
        $matches = $xpath->query('./*[local-name()="'.$name.'"]', $parent);
        if ($matches === false || $matches->length === 0) {
            return null;
        }

        $firstMatch = $matches->item(0);
        if (! $firstMatch instanceof DOMElement) {
            return null;
        }

        $text = trim($firstMatch->textContent);

        return $text !== '' ? $text : null;
    }

    protected function parseDate(?string $value): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    protected function externalIdFromUrl(string $url): ?string
    {
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        foreach (['t', 'p', 'post', 'id'] as $key) {
            if (isset($query[$key]) && is_scalar($query[$key]) && (string) $query[$key] !== '') {
                return (string) $query[$key];
            }
        }

        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        if ($path === '') {
            return null;
        }

        if (preg_match('/(?:^|\/)[^\/]*\.([0-9]+)(?:$|\/)/', $path, $matches) === 1) {
            return $matches[1];
        }

        $segments = explode('/', $path);
        $lastSegment = end($segments);
        $lastSegment = preg_replace('/\.[a-z0-9]+$/i', '', $lastSegment);

        return $lastSegment !== null && $lastSegment !== '' ? $lastSegment : null;
    }

    protected function absoluteUrl(string $url, string $baseUrl): string
    {
        if (filter_var($url, FILTER_VALIDATE_URL) !== false) {
            return $url;
        }

        $base = parse_url($baseUrl);
        $origin = ($base['scheme'] ?? 'https').'://'.($base['host'] ?? '');

        if (str_starts_with($url, '//')) {
            return ($base['scheme'] ?? 'https').':'.$url;
        }

        if (str_starts_with($url, '/')) {
            return rtrim($origin, '/').'/'.ltrim($url, '/');
        }

        $basePath = (string) ($base['path'] ?? '/');
        $directory = str_ends_with($basePath, '/')
            ? $basePath
            : substr($basePath, 0, strrpos($basePath, '/') + 1);
        $relativePath = str_starts_with($url, './') ? substr($url, 2) : $url;

        return rtrim($origin, '/').rtrim($directory, '/').'/'.ltrim($relativePath, '/');
    }

    /**
     * Reject a URL whose host does not match the adapter's own source domain.
     * Cursor metadata (e.g. an operator-supplied thread URL) must never let an
     * adapter fetch an arbitrary host.
     */
    protected function isSameHost(string $url, string $baseUrl): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $baseHost = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));

        return $host !== '' && $host === $baseHost;
    }

    protected function pageUrl(string $url, int $page): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        return $page > 1 ? $url.$separator.'page='.$page : $url;
    }

    protected function offsetUrl(string $url, int $page, int $perPage = 50): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        return $page > 1 ? $url.$separator.'start='.(($page - 1) * $perPage) : $url;
    }

    protected function loadHtml(string $payload): ?DOMDocument
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML($payload, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? $dom : null;
    }

    protected function loadXml(string $payload): ?DOMDocument
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($payload, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? $dom : null;
    }
}
