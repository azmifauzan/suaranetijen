<?php

use App\Domains\Sources\Adapters\KaskusAdapter;
use App\Domains\Sources\Adapters\LowEndTalkAdapter;
use App\Domains\Sources\Adapters\YouTubeAdapter;
use App\Domains\Sources\Contracts\CrawlCursor;
use App\Domains\Sources\Contracts\FetchedDocument;
use App\Domains\Sources\Contracts\SourceAdapter;
use App\Domains\Sources\Contracts\SourceDocumentRef;
use App\Domains\Sources\Contracts\SourceHealth;
use App\Domains\Sources\Enums\SourceHealthState;
use App\Domains\Sources\Models\Source;
use App\Domains\Sources\Services\SourceRegistry;
use Database\Seeders\SourceSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

function waveTwoSourceFixture(string $source, string $file): string
{
    return (string) file_get_contents(base_path("tests/Fixtures/Sources/{$source}/{$file}"));
}

it('runs the YouTube adapter through API preflight, search pagination, comments pagination, and extraction', function () {
    config([
        'sources.youtube.api_key' => 'test-key',
        'sources.youtube.max_comment_pages' => 2,
    ]);

    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if ($path === '/youtube/v3/videos') {
            return Http::response('{"items":[{"id":"dQw4w9WgXcQ"}]}', 200);
        }

        if ($path === '/youtube/v3/search') {
            return Http::response(waveTwoSourceFixture(
                'youtube',
                isset($query['pageToken']) ? 'search-page-2.json' : 'search-page-1.json'
            ), 200);
        }

        if ($path === '/youtube/v3/commentThreads') {
            return Http::response(waveTwoSourceFixture(
                'youtube',
                isset($query['pageToken']) ? 'comments-page-2.json' : 'comments-page-1.json'
            ), 200);
        }

        throw new RuntimeException("Unexpected YouTube request [{$request->url()}].");
    });

    $adapter = new YouTubeAdapter;
    $firstBatch = $adapter->discover(new CrawlCursor('youtube', metadata: ['queries' => ['VPS Biznet Gio']]));
    $secondBatch = $adapter->discover($firstBatch->nextCursor);
    $fetched = $adapter->fetch($firstBatch->documents[0]);
    $opinions = iterator_to_array($adapter->extract($fetched));

    expect($adapter->preflight()->isHealthy())->toBeTrue();
    expect($firstBatch->documents)->toHaveCount(1)
        ->and($firstBatch->hasMore)->toBeTrue()
        ->and($secondBatch->documents)->toHaveCount(1)
        ->and($secondBatch->hasMore)->toBeFalse();
    expect($opinions)->toHaveCount(2)
        ->and($opinions[0]->text)->toContain('informatif')
        ->and($opinions[1]->text)->toContain('lambat');
});

it('treats a video with disabled comments as having no comments instead of failing', function () {
    config(['sources.youtube.api_key' => 'test-key']);

    Http::fake([
        'https://www.googleapis.com/youtube/v3/commentThreads*' => Http::response([
            'error' => [
                'code' => 403,
                'message' => 'The video identified by the <code>videoId</code> parameter has disabled comments.',
                'errors' => [['reason' => 'commentsDisabled', 'domain' => 'youtube.commentThread']],
            ],
        ], 403),
    ]);

    $adapter = new YouTubeAdapter;
    $fetched = $adapter->fetch(new SourceDocumentRef('youtube', 'abc123', 'https://youtu.be/abc123', 'Video'));

    expect(iterator_to_array($adapter->extract($fetched)))->toBe([]);
});

it('still fails on other YouTube 403 errors such as an exhausted quota', function () {
    config(['sources.youtube.api_key' => 'test-key']);

    Http::fake([
        'https://www.googleapis.com/youtube/v3/commentThreads*' => Http::response([
            'error' => ['code' => 403, 'message' => 'quota exceeded', 'errors' => [['reason' => 'quotaExceeded']]],
        ], 403),
    ]);

    (new YouTubeAdapter)->fetch(new SourceDocumentRef('youtube', 'abc123', 'https://youtu.be/abc123', 'Video'));
})->throws(RequestException::class);

it('reports YouTube as policy_disabled when its API key is missing', function () {
    config(['sources.youtube.api_key' => null]);

    Http::preventStrayRequests();

    $health = (new YouTubeAdapter)->preflight();

    expect($health)->toBeInstanceOf(SourceHealth::class)
        ->and($health->status)->toBe(SourceHealthState::PolicyDisabled)
        ->and($health->message)->toContain('YOUTUBE_API_KEY')
        ->and($health->details['reason'])->toBe('missing_api_key');
});

it('runs the KASKUS adapter only when the public page and robots preflight pass', function () {
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        return match (true) {
            $request->url() === 'https://www.kaskus.co.id/' => Http::response('ok'),
            $request->url() === 'https://www.kaskus.co.id/robots.txt' => Http::response("User-agent: *\nAllow: /\n"),
            str_contains($request->url(), '/search') => Http::response(waveTwoSourceFixture('kaskus', 'listing.html')),
            str_contains($request->url(), '/thread/12345/') => Http::response(waveTwoSourceFixture('kaskus', 'thread.html')),
            default => throw new RuntimeException("Unexpected KASKUS request [{$request->url()}]."),
        };
    });

    $adapter = new KaskusAdapter;
    $health = $adapter->preflight();
    $batch = $adapter->discover(new CrawlCursor('kaskus', metadata: ['query' => 'VPS']));
    $opinions = iterator_to_array($adapter->extract($adapter->fetch($batch->documents[0])));

    expect($health->isHealthy())->toBeTrue()
        ->and($batch->documents)->toHaveCount(2)
        ->and($batch->documents[0]->externalId)->toBe('12345')
        ->and($opinions)->toHaveCount(1)
        ->and($opinions[0]->text)->toContain('stabil')
        ->and($opinions[0]->text)->not->toContain('WTS')
        ->and($opinions[0]->text)->not->toContain('murah');
});

it('extracts the full hex ObjectId thread id instead of truncating it to its leading digits', function () {
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        return match (true) {
            str_contains($request->url(), '/komunitas/28/otomotif') => Http::response(
                '<a href="/thread/6a979916e2919ca47207a8da/cars-and-coffee">Cars and Coffee</a>'
            ),
            default => throw new RuntimeException("Unexpected KASKUS request [{$request->url()}]."),
        };
    });

    $adapter = new KaskusAdapter;
    $batch = $adapter->discover(new CrawlCursor('kaskus_otomotif', metadata: [
        'listing_url' => 'https://www.kaskus.co.id/komunitas/28/otomotif',
    ]));

    expect($batch->documents)->toHaveCount(1)
        ->and($batch->documents[0]->externalId)->toBe('6a979916e2919ca47207a8da');
});

it('rejects a KASKUS thread_url pointing outside the kaskus.co.id host without crawling it', function () {
    Http::preventStrayRequests();

    $batch = (new KaskusAdapter)->discover(new CrawlCursor('kaskus', metadata: [
        'thread_urls' => ['https://evil.example.com/thread/12345/'],
    ]));

    expect($batch->documents)->toBe([])
        ->and($batch->hasMore)->toBeFalse();
});

it('reports KASKUS as policy_disabled when robots disallows all user agents', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://www.kaskus.co.id/' => Http::response('ok'),
        'https://www.kaskus.co.id/robots.txt' => Http::response("User-agent: *\nDisallow: /\n"),
    ]);

    $health = (new KaskusAdapter)->preflight();

    expect($health->status)->toBe(SourceHealthState::PolicyDisabled)
        ->and($health->message)->toContain('robots.txt');
});

it('rotates to the next tracked entity name once the current KASKUS search has no threads', function () {
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        return match (true) {
            $request->url() === 'https://www.kaskus.co.id/' => Http::response('ok'),
            str_contains($request->url(), 'q=Samsung') => Http::response('<html><body>no threads here</body></html>'),
            str_contains($request->url(), 'q=Anies') => Http::response(waveTwoSourceFixture('kaskus', 'listing.html')),
            default => throw new RuntimeException("Unexpected KASKUS request [{$request->url()}]."),
        };
    });

    $adapter = new KaskusAdapter;
    $firstBatch = $adapter->discover(new CrawlCursor('kaskus', metadata: ['queries' => ['Samsung', 'Anies']]));
    $secondBatch = $adapter->discover($firstBatch->nextCursor);

    expect($firstBatch->documents)->toBe([])
        ->and($firstBatch->nextCursor->metadata['query_index'])->toBe(1)
        ->and($firstBatch->nextCursor->metadata['page'])->toBe(1)
        ->and($secondBatch->documents)->toHaveCount(2);
});

it('wraps KASKUS query rotation back to the first entity name instead of searching forever', function () {
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        return match (true) {
            $request->url() === 'https://www.kaskus.co.id/' => Http::response('ok'),
            str_contains($request->url(), 'q=Anies') => Http::response('<html><body>no threads here</body></html>'),
            default => throw new RuntimeException("Unexpected KASKUS request [{$request->url()}]."),
        };
    });

    $adapter = new KaskusAdapter;
    $batch = $adapter->discover(new CrawlCursor('kaskus', metadata: [
        'queries' => ['Samsung', 'Anies'],
        'query_index' => 1,
        'page' => 5,
    ]));

    expect($batch->documents)->toBe([])
        ->and($batch->nextCursor->metadata['query_index'])->toBe(0)
        ->and($batch->nextCursor->metadata['page'])->toBe(1);
});

it('keeps a KASKUS source with an explicit listing_url scoped to that subforum, ignoring tracked entity queries', function () {
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        return match (true) {
            $request->url() === 'https://www.kaskus.co.id/' => Http::response('ok'),
            str_contains($request->url(), '/komunitas/1167/berita-dan-politik-indonesia') => Http::response(waveTwoSourceFixture('kaskus', 'listing.html')),
            default => throw new RuntimeException("Unexpected KASKUS request [{$request->url()}]."),
        };
    });

    $adapter = new KaskusAdapter;
    $batch = $adapter->discover(new CrawlCursor('kaskus', metadata: [
        'listing_url' => 'https://www.kaskus.co.id/komunitas/1167/berita-dan-politik-indonesia',
        'queries' => ['Samsung'],
    ]));

    expect($batch->documents)->toHaveCount(2)
        ->and($batch->nextCursor->metadata['listing_url'])->toBe('https://www.kaskus.co.id/komunitas/1167/berita-dan-politik-indonesia')
        ->and($batch->nextCursor->metadata['page'])->toBe(2);
});

it('wraps an explicit KASKUS listing back to page 1 once a page has no threads, instead of paging past the end forever', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://www.kaskus.co.id/komunitas/306/fashion?page=412' => Http::response('<html><body>tidak ada thread</body></html>'),
    ]);

    $batch = (new KaskusAdapter)->discover(new CrawlCursor('kaskus_fashion', metadata: [
        'listing_url' => 'https://www.kaskus.co.id/komunitas/306/fashion',
        'page' => 412,
    ]));

    expect($batch->documents)->toBe([])
        ->and($batch->hasMore)->toBeFalse()
        ->and($batch->nextCursor->cursorValue)->toBe('page_1')
        ->and($batch->nextCursor->metadata['page'])->toBe(1)
        ->and($batch->nextCursor->metadata['listing_url'])->toBe('https://www.kaskus.co.id/komunitas/306/fashion');
});

it('keeps an empty first page of an explicit KASKUS listing on page 1 rather than skipping ahead', function () {
    Http::preventStrayRequests();
    Http::fake(['https://www.kaskus.co.id/komunitas/306/fashion' => Http::response('<html></html>')]);

    $batch = (new KaskusAdapter)->discover(new CrawlCursor('kaskus_fashion', metadata: [
        'listing_url' => 'https://www.kaskus.co.id/komunitas/306/fashion',
    ]));

    expect($batch->nextCursor->metadata['page'])->toBe(1);
});

it('polls the public politics listing from page 1 on every cycle despite a stale cursor', function (bool $hasThreads, int $documentCount) {
    $this->seed(SourceSeeder::class);
    $source = Source::where('key', 'kaskus_politik')->firstOrFail();
    $listingUrl = 'https://www.kaskus.co.id/komunitas/10/berita-dan-politik';
    Http::preventStrayRequests();
    Http::fake([$listingUrl => Http::response($hasThreads ? waveTwoSourceFixture('kaskus', 'listing.html') : '<html></html>')]);

    $adapter = new KaskusAdapter;
    $first = $adapter->discover(new CrawlCursor($source->key, cursorValue: 'page_18', metadata: [
        ...$source->crawl_policy,
        'page' => 18,
    ]));
    $second = $adapter->discover($first->nextCursor);

    expect($first->documents)->toHaveCount($documentCount)
        ->and($first->hasMore)->toBeFalse()
        ->and($first->nextCursor->cursorValue)->toBe('page_1')
        ->and($first->nextCursor->metadata['page'])->toBe(1)
        ->and($second->documents)->toHaveCount($documentCount)
        ->and($second->hasMore)->toBeFalse()
        ->and($second->nextCursor->metadata['page'])->toBe(1);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === $listingUrl);
})->with([
    'rendered threads' => [true, 2],
    'empty render' => [false, 0],
]);

it('ignores hot-thread widgets before deduplicating community listing links', function () {
    $url = 'https://www.kaskus.co.id/komunitas/10/berita-dan-politik';
    Http::preventStrayRequests();
    Http::fake([$url => Http::response(waveTwoSourceFixture('kaskus', 'politics-listing.html'))]);

    $batch = (new KaskusAdapter)->discover(new CrawlCursor('kaskus_politik', metadata: [
        'listing_url' => $url,
        'single_page' => true,
    ]));

    expect(array_map(fn (SourceDocumentRef $document): string => $document->externalId, $batch->documents))
        ->toBe(['12345', '12346']);
    expect($batch->documents[0]->canonicalUrl)->toBe('https://www.kaskus.co.id/thread/12345/diskusi?ref=threadlist-10&med=thread_list');
    Http::assertSentCount(1);
});

it('extracts politics replies without treating the news starter or display names as opinions', function () {
    $document = new FetchedDocument(
        ref: new SourceDocumentRef('kaskus_politik', '12345', 'https://www.kaskus.co.id/thread/12345/diskusi'),
        rawPayload: waveTwoSourceFixture('kaskus', 'politics-thread.html'),
        contentType: 'text/html',
        fetchedAt: now()->toImmutable()
    );

    $opinions = iterator_to_array((new KaskusAdapter)->extract($document));

    expect(array_map(fn ($opinion): string => $opinion->text, $opinions))->toBe([
        'Menurut saya Prabowo kerjanya bagus.',
        'Saya kecewa dengan keputusan Gibran.',
    ]);
});

it('runs the LowEndTalk adapter only across Reviews, Providers, and Outages', function () {
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        return match (true) {
            $request->url() === 'https://lowendtalk.com/' => Http::response('ok'),
            str_contains($request->url(), '/categories/reviews') => Http::response(waveTwoSourceFixture('lowendtalk', 'listing.html')),
            str_contains($request->url(), '/discussion/555/') => Http::response(waveTwoSourceFixture('lowendtalk', 'thread.html')),
            default => throw new RuntimeException("Unexpected LowEndTalk request [{$request->url()}]."),
        };
    });

    $adapter = new LowEndTalkAdapter;
    $batch = $adapter->discover(new CrawlCursor('lowendtalk', metadata: [
        'category_urls' => ['https://lowendtalk.com/categories/reviews'],
    ]));
    $opinions = iterator_to_array($adapter->extract($adapter->fetch($batch->documents[0])));

    expect($adapter->preflight()->isHealthy())->toBeTrue()
        ->and($batch->documents)->toHaveCount(2)
        ->and($batch->documents[0]->externalId)->toBe('555')
        ->and($opinions)->toHaveCount(1)
        ->and($opinions[0]->text)->toContain('uptime')
        ->and($opinions[0]->text)->not->toContain('Quoted message')
        ->and($opinions[0]->text)->not->toContain('Offer');
});

it('keeps discovering LowEndTalk pages across cycles instead of freezing after the first', function () {
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        return match (true) {
            str_contains($request->url(), '/categories/reviews') => Http::response(waveTwoSourceFixture('lowendtalk', 'listing.html')),
            default => throw new RuntimeException("Unexpected LowEndTalk request [{$request->url()}]."),
        };
    });

    // Cold-start cursor, same as a source's very first discovery cycle: no
    // 'category_urls' in metadata yet, so it resolves from config() only —
    // this is the shape that exposed the bug in production.
    $adapter = new LowEndTalkAdapter;
    $firstBatch = $adapter->discover(new CrawlCursor('lowendtalk'));
    $secondBatch = $adapter->discover($firstBatch->nextCursor);

    expect($firstBatch->nextCursor)->not->toBeNull()
        ->and($firstBatch->nextCursor->cursorValue)->toBe('page_2')
        ->and($secondBatch->documents)->toHaveCount(2)
        ->and($secondBatch->nextCursor)->not->toBeNull()
        ->and($secondBatch->nextCursor->cursorValue)->toBe('page_3');
});

it('rejects the LowEndTalk Offers category without making a request', function () {
    Http::preventStrayRequests();

    $batch = (new LowEndTalkAdapter)->discover(new CrawlCursor('lowendtalk', metadata: [
        'category_urls' => ['https://lowendtalk.com/categories/offers'],
    ]));

    expect($batch->documents)->toBe([])
        ->and($batch->hasMore)->toBeFalse();
});

it('rejects a LowEndTalk thread_url pointing outside the lowendtalk.com host without crawling it', function () {
    Http::preventStrayRequests();

    $batch = (new LowEndTalkAdapter)->discover(new CrawlCursor('lowendtalk', metadata: [
        'thread_urls' => ['https://evil.example.com/discussion/555/'],
    ]));

    expect($batch->documents)->toBe([])
        ->and($batch->hasMore)->toBeFalse();
});

it('routes KASKUS discovery through FlareSolverr when configured, instead of requesting the site directly', function () {
    config(['services.flaresolverr.url' => 'http://flaresolverr:8191', 'services.flaresolverr.max_timeout_ms' => 45000]);

    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        if ($request->url() === 'https://www.kaskus.co.id/') {
            return Http::response('ok');
        }

        if ($request->url() === 'https://www.kaskus.co.id/robots.txt') {
            return Http::response("User-agent: *\nAllow: /\n");
        }

        if ($request->url() === 'http://flaresolverr:8191/v1' && $request->method() === 'POST' && $request['cmd'] === 'sessions.destroy') {
            return Http::response(['status' => 'ok']);
        }

        if ($request->url() === 'http://flaresolverr:8191/v1' && $request->method() === 'POST' && $request['cmd'] === 'sessions.create') {
            return Http::response(['status' => 'ok', 'session' => $request['session']]);
        }

        if ($request->url() === 'http://flaresolverr:8191/v1' && $request->method() === 'POST') {
            $targetUrl = $request['url'];
            $isPreflight = in_array($targetUrl, ['https://www.kaskus.co.id/', 'https://www.kaskus.co.id/robots.txt'], true);
            $wait = $isPreflight ? 0 : (str_contains($targetUrl, '/komunitas/') ? 8 : 3);
            expect($request['cmd'])->toBe('request.get')
                ->and($request['maxTimeout'])->toBe($isPreflight ? 75000 : 45000)
                ->and($request['waitInSeconds'])->toBe($wait)
                ->and($request['session'])->not->toBeEmpty();

            $body = match (true) {
                $targetUrl === 'https://www.kaskus.co.id/' => 'ok',
                $targetUrl === 'https://www.kaskus.co.id/robots.txt' => "User-agent: *\nAllow: /\n",
                str_contains($targetUrl, '/search') => waveTwoSourceFixture('kaskus', 'listing.html'),
                str_contains($targetUrl, '/komunitas/') => waveTwoSourceFixture('kaskus', 'politics-listing.html'),
                str_contains($targetUrl, '/thread/') => waveTwoSourceFixture('kaskus', 'thread.html'),
                default => throw new RuntimeException("Unexpected KASKUS target [{$targetUrl}]."),
            };

            return Http::response([
                'status' => 'ok',
                'solution' => [
                    'status' => 200,
                    'response' => $body,
                ],
            ]);
        }

        throw new RuntimeException("Unexpected request [{$request->method()} {$request->url()}].");
    });

    $adapter = new KaskusAdapter;
    $health = $adapter->preflight();
    $batch = $adapter->discover(new CrawlCursor('kaskus', metadata: ['query' => 'VPS']));
    $communityBatch = $adapter->discover(new CrawlCursor('kaskus_politik', metadata: [
        'listing_url' => 'https://www.kaskus.co.id/komunitas/10/berita-dan-politik',
        'single_page' => true,
    ]));
    $opinions = iterator_to_array($adapter->extract($adapter->fetch($batch->documents[0])));

    expect($health->isHealthy())->toBeTrue()
        ->and($batch->documents)->toHaveCount(2)
        ->and($communityBatch->documents)->toHaveCount(2)
        ->and($opinions)->toHaveCount(1)
        ->and($batch->documents[0]->externalId)->toBe('12345');
});

it('resolves every wave two adapter through the source registry', function () {
    $registry = app(SourceRegistry::class);

    foreach ([
        'youtube' => YouTubeAdapter::class,
        'kaskus' => KaskusAdapter::class,
        'lowendtalk' => LowEndTalkAdapter::class,
    ] as $key => $expectedClass) {
        $source = new Source(['key' => $key, 'adapter' => $key]);

        expect($registry->resolve($source))->toBeInstanceOf($expectedClass)
            ->and($registry->resolve($source))->toBeInstanceOf(SourceAdapter::class);
    }
});

it('pages LowEndTalk with /pN and moves to the next category past the last page', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://lowendtalk.com/categories/reviews/p2' => Http::response('<a href="/discussion/1/pinned">pinned</a>', 404),
        'https://lowendtalk.com/categories/outages' => Http::response(waveTwoSourceFixture('lowendtalk', 'listing.html')),
    ]);

    $adapter = new LowEndTalkAdapter;
    $pastEnd = $adapter->discover(new CrawlCursor('lowendtalk', metadata: [
        'category_urls' => ['https://lowendtalk.com/categories/reviews', 'https://lowendtalk.com/categories/outages'],
        'category_index' => 0,
        'page' => 2,
    ]));
    $next = $adapter->discover($pastEnd->nextCursor);

    expect($pastEnd->documents)->toBe([])
        ->and($pastEnd->nextCursor->cursorValue)->toBe('page_1')
        ->and($pastEnd->nextCursor->metadata['category_index'])->toBe(1)
        ->and($next->documents)->toHaveCount(2);
});
