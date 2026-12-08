<?php

use App\Domains\Sources\Adapters\MediaKonsumenAdapter;
use App\Domains\Sources\Contracts\CrawlCursor;
use App\Domains\Sources\Contracts\SourceAdapter;
use App\Domains\Sources\Models\Source;
use App\Domains\Sources\Services\SourceRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function mediaKonsumenFixture(string $file): string
{
    return (string) file_get_contents(base_path("tests/Fixtures/Sources/mediakonsumen/{$file}"));
}

it('runs the MediaKonsumen adapter through preflight, feed discovery, fetch, and extraction', function () {
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        return match (true) {
            $request->url() === 'https://mediakonsumen.com/' => Http::response('ok'),
            $request->url() === 'https://mediakonsumen.com/feed' => Http::response(mediaKonsumenFixture('feed.xml')),
            str_contains($request->url(), '/surat-pembaca/layanan-internet-contoh-provider-lambat') => Http::response(mediaKonsumenFixture('article.html')),
            default => throw new RuntimeException("Unexpected MediaKonsumen request [{$request->url()}]."),
        };
    });

    $adapter = new MediaKonsumenAdapter;
    $batch = $adapter->discover(CrawlCursor::initial('mediakonsumen'));
    $opinions = iterator_to_array($adapter->extract($adapter->fetch($batch->documents[0])));

    expect($adapter->preflight()->isHealthy())->toBeTrue()
        ->and($batch->documents)->toHaveCount(2)
        ->and($batch->documents[0]->externalId)->toBe('https://mediakonsumen.com/?p=100001')
        ->and($batch->documents[1]->externalId)->toBe('https://mediakonsumen.com/?p=100002')
        ->and($opinions)->toHaveCount(1)
        ->and($opinions[0]->text)->toContain('lambat')
        ->and($opinions[0]->text)->not->toContain('adsbygoogle')
        ->and($opinions[0]->text)->not->toContain('buatan pengguna');
});

it('paginates the MediaKonsumen feed with paged= instead of page=, which WordPress ignores for feeds', function () {
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        if (in_array($request->url(), ['https://mediakonsumen.com/feed', 'https://mediakonsumen.com/feed?paged=2'], true)) {
            return Http::response(mediaKonsumenFixture('feed.xml'));
        }

        throw new RuntimeException("Unexpected MediaKonsumen request [{$request->url()}].");
    });

    $adapter = new MediaKonsumenAdapter;
    $batch = $adapter->discover(new CrawlCursor('mediakonsumen', metadata: ['page' => 2]));

    expect($batch->documents)->toHaveCount(2);
});

it('resolves the MediaKonsumen adapter through the source registry', function () {
    $registry = app(SourceRegistry::class);
    $source = new Source(['key' => 'mediakonsumen', 'adapter' => 'mediakonsumen']);

    expect($registry->resolve($source))->toBeInstanceOf(MediaKonsumenAdapter::class)
        ->and($registry->resolve($source))->toBeInstanceOf(SourceAdapter::class);
});

it('wraps back to page 1 when the feed 404s past its last page instead of failing forever', function () {
    Http::fake([
        'https://mediakonsumen.com/feed?paged=99' => Http::response('<?xml version="1.0"?><rss/>', 404),
    ]);

    $cursor = new CrawlCursor(
        sourceKey: 'mediakonsumen',
        cursorValue: 'page_99',
        metadata: ['page' => 99, 'feed_url' => 'https://mediakonsumen.com/feed']
    );

    $batch = (new MediaKonsumenAdapter)->discover($cursor);

    expect($batch->documents)->toBe([])
        ->and($batch->hasMore)->toBeFalse()
        ->and($batch->nextCursor->cursorValue)->toBe('page_1')
        ->and($batch->nextCursor->metadata['page'])->toBe(1);
});

it('reads the newest posts on every cycle while it walks the archive', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://mediakonsumen.com/feed' => Http::response(mediaKonsumenFixture('feed.xml')),
        'https://mediakonsumen.com/feed?paged=80' => Http::response(
            '<?xml version="1.0"?><rss><channel><item><title>Arsip</title><link>https://mediakonsumen.com/arsip</link><guid>https://mediakonsumen.com/?p=5</guid></item></channel></rss>'
        ),
    ]);

    $batch = (new MediaKonsumenAdapter)->discover(new CrawlCursor('mediakonsumen', metadata: ['page' => 80]));

    expect(array_column($batch->documents, 'externalId'))->toBe([
        'https://mediakonsumen.com/?p=100001',
        'https://mediakonsumen.com/?p=100002',
        'https://mediakonsumen.com/?p=5',
    ])->and($batch->nextCursor->cursorValue)->toBe('page_81');
});
