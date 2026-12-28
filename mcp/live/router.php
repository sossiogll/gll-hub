<?php

declare(strict_types=1);

/*
 * The real core, with the invented package of its tests, for the tests in ../live_test.go: `php -S <address> router.php`.
 * Beside the API it serves /live/new, a published book and its tokens, and /live/person, what a person does in the panel.
 * It hands out tokens to anyone who asks: it is for a throwaway database only.
 */

use App\Content\DraftTokens;
use App\Content\EntryEditor;
use App\Content\EntryInput;
use App\Models\Draft;
use App\Models\EntryVersion;
use App\Models\User;
use App\Packages\PackageDiscovery;
use App\Packages\PackageRegistry;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->beforeBootstrapping(RegisterProviders::class, static fn ($app) => $app['config']->set([
    'gllhub.packages.path' => '/nonexistent',
    // One file for several requests at once: whoever finds it busy waits, as on MariaDB.
    'database.connections.sqlite.journal_mode' => 'WAL',
    'database.connections.sqlite.busy_timeout' => 5000,
    'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
]));

$input = static fn (EntryVersion $version, array $changes): EntryInput => new EntryInput(...$changes + [
    'title' => $version->title, 'slug' => $version->slug, 'summary' => $version->summary, 'body' => $version->body,
    'language' => $version->language, 'publishedAt' => $version->entry->published_at, 'fields' => $version->entry->fields + $version->fields,
    'curated' => $version->entry->curated + $version->curated, 'published' => $version->published,
]);

$app->booted(static function () use ($app, $input): void {
    $app->instance(PackageRegistry::class, (new PackageDiscovery(__DIR__ . '/installed.json'))->populate(new PackageRegistry()));

    Route::get('/live/new', static function (EntryEditor $editor): array {
        $name = 'dune-' . bin2hex(random_bytes(4));
        $editor->create('book', new EntryInput(
            title: $name, slug: null, summary: 'Sand', body: 'Spice', language: 'en', publishedAt: now(),
            fields: ['isbn' => '1', 'claim' => 'Who controls it'], curated: [], published: true,
        ), null);
        $user = User::factory()->create();
        $expired = DraftTokens::issue($user, $name, 1);
        $user->tokens()->update(['expires_at' => now()->subMinute()]);

        return ['slug' => $name, 'expired' => $expired, 'token' => DraftTokens::issue($user, $name, 1), 'other' => DraftTokens::issue($user, "{$name}-other", 1)];
    });

    Route::get('/live/person/{does}/{draft}', static function (EntryEditor $editor, string $does, string $draft) use ($input): array {
        $version = Draft::findOrFail($draft)->version;
        match ($does) {
            'save' => $editor->update($version, $input($version, ['title' => 'By a person'])),
            'publish' => $editor->update($version, $input($version, ['published' => true, 'publishedAt' => $version->entry->published_at ?? now()])),
            'discard' => $editor->discard($version),
            'rewrite-original' => $editor->update($version->entry->originalVersion, $input($version->entry->originalVersion, ['body' => 'Spice, again'])),
        };
        $version->refresh();

        return ['title' => $version->title, 'body' => $version->body, 'to_review' => $version->isToReview($version->entry->originalVersion), 'versions' => $version->entry->versions()->count()];
    });
});

$app->handleRequest(Request::capture());
