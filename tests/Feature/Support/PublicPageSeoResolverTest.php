<?php

use App\Models\ChangelogRelease;
use App\Models\KnowledgeArticle;
use App\Models\KnowledgeSection;
use App\Support\Seo\PublicPageSeoResolver;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

function g8SeoRequest(string $routeName, array $parameters = []): Request
{
    $request = Request::create('/g8');
    $route = (new Route('GET', '/g8', fn () => null))->name($routeName);
    $route->bind($request);
    foreach ($parameters as $key => $value) {
        $route->setParameter($key, $value);
    }
    $request->setRouteResolver(fn () => $route);

    return $request;
}

it('returns no seo data for private routes', function () {
    expect(app(PublicPageSeoResolver::class)->resolve(g8SeoRequest('dashboard')))->toBeNull();
});

it('uses fallback copy for missing changelog releases', function () {
    $label = '9.9.9';
    $seo = app(PublicPageSeoResolver::class)->resolve(g8SeoRequest('changelog.show', ['versionLabel' => $label]));

    expect($seo['title'])->toContain($label)
        ->and($seo['description'])->not->toBe('')
        ->and($seo['og_type'])->toBe('article');
});

it('uses the fallback title for a release without a translated title', function () {
    $release = ChangelogRelease::factory()->published()->create();

    $seo = app(PublicPageSeoResolver::class)->resolve(
        g8SeoRequest('changelog.show', ['versionLabel' => $release->version_label]),
    );

    expect($seo['title'])->toContain($release->version_label);
});

it('uses fallback copy for unknown or missing help center content', function (string $route, string $parameter, string $value) {
    $seo = app(PublicPageSeoResolver::class)->resolve(g8SeoRequest($route, [$parameter => $value]));

    expect($seo['title'])->toBe(trans('seo.pages')[$route]['fallback_title'])
        ->and($seo['json_ld'])->toHaveCount(1);
})->with([
    ['help-center.sections.show', 'knowledgeSection', 'nope'],
    ['help-center.articles.show', 'knowledgeArticle', 'nope'],
]);

it('describes a published section and article, including model bound parameters', function () {
    $section = KnowledgeSection::factory()->create();
    $section->translations()->create(['locale' => 'en', 'title' => 'Basics', 'description' => 'All basics']);
    $article = KnowledgeArticle::factory()->create(['section_id' => $section->id]);
    $article->translations()->create(['locale' => 'en', 'title' => 'Start', 'excerpt' => 'How to start', 'body' => 'b']);
    $resolver = app(PublicPageSeoResolver::class);

    $sectionSeo = $resolver->resolve(g8SeoRequest('help-center.sections.show', ['knowledgeSection' => $section]));
    $articleSeo = $resolver->resolve(g8SeoRequest('help-center.articles.show', ['knowledgeArticle' => $article]));

    expect($sectionSeo['title'])->toBe('Basics')
        ->and($sectionSeo['description'])->toBe('All basics')
        ->and($articleSeo['title'])->toBe('Start | Basics')
        ->and($articleSeo['json_ld'][1]['@type'])->toBe('Article');
});

it('hides articles whose section is not published', function () {
    $section = KnowledgeSection::factory()->unpublished()->create();
    $article = KnowledgeArticle::factory()->create(['section_id' => $section->id]);

    $seo = app(PublicPageSeoResolver::class)->resolve(
        g8SeoRequest('help-center.articles.show', ['knowledgeArticle' => $article->slug]),
    );

    expect($seo['title'])->toBe(trans('seo.pages')['help-center.articles.show']['fallback_title']);
});

it('returns the fallback when a translation entry is absent', function () {
    $resolver = app(PublicPageSeoResolver::class);
    $translate = fn () => $this->pageTranslation('missing.route', 'title', 'Default');

    expect($translate->call($resolver))->toBe('Default');
});

it('reports no slug for empty or unexpected route values', function () {
    $resolver = app(PublicPageSeoResolver::class);

    expect((fn () => [$this->routeSlug(''), $this->routeSlug(12)])->call($resolver))->toBe([null, null]);

    $request = g8SeoRequest('help-center.sections.show');
    expect((fn () => [$this->resolveKnowledgeSection($request, 'en'), $this->resolveKnowledgeArticle($request, 'en'), $this->resolveChangelogRelease($request, 'en')])->call($resolver))
        ->toBe([null, null, null]);
});
