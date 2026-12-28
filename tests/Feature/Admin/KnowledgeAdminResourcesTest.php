<?php

use App\Models\ContextualHelpEntry;
use App\Models\KnowledgeArticle;
use App\Models\KnowledgeArticleTranslation;
use App\Models\KnowledgeSection;
use App\Models\KnowledgeSectionTranslation;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $this->actingAs($admin);

    $this->section = KnowledgeSection::factory()->create(['slug' => 'basics', 'sort_order' => 1]);
    $this->article = KnowledgeArticle::factory()->create(['section_id' => $this->section->id, 'slug' => 'start', 'sort_order' => 1, 'published_at' => '2026-03-04 10:20:00']);
    KnowledgeArticle::factory()->unpublished()->create(['section_id' => $this->section->id, 'sort_order' => 2]);
});

function g3TranslateKnowledge(KnowledgeSection $section, KnowledgeArticle $article, array $locales): void
{
    foreach ($locales as $locale) {
        KnowledgeSectionTranslation::create(['section_id' => $section->id, 'locale' => $locale, 'title' => "Section {$locale}", 'description' => "About {$locale}"]);
        KnowledgeArticleTranslation::create(['article_id' => $article->id, 'locale' => $locale, 'title' => "Article {$locale}", 'excerpt' => "Excerpt {$locale}", 'body' => "<p>{$locale}</p>"]);
    }
}

dataset('knowledge locales', [
    'italian preferred' => [['en', 'it'], 'it'],
    'first available' => [['fr', 'en'], 'en'],
]);

test('knowledge section pages expose titles, locales and article counts', function (array $locales, string $primary) {
    g3TranslateKnowledge($this->section, $this->article, $locales);

    $this->get(route('admin.knowledge-sections.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('sections.data.0.slug', 'basics')
        ->where('sections.data.0.title', "Section {$primary}")
        ->where('sections.data.0.description', "About {$primary}")
        ->where('sections.data.0.locales', collect($locales)->sort()->values()->all())
        ->where('sections.data.0.article_count', 2)
        ->where('sections.data.0.published_article_count', 1));

    $this->get(route('admin.knowledge-sections.edit', $this->section->uuid))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('section.uuid', $this->section->uuid)
        ->where('section.article_count', 2)
        ->where('section.translations.0.locale', collect($locales)->sort()->first())
        ->has('section.translations', 2));
})->with('knowledge locales');

test('knowledge article pages expose the article with its section', function (array $locales, string $primary) {
    g3TranslateKnowledge($this->section, $this->article, $locales);

    $this->get(route('admin.knowledge-articles.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('articles.data.0.slug', 'start')
        ->where('articles.data.0.title', "Article {$primary}")
        ->where('articles.data.0.excerpt', "Excerpt {$primary}")
        ->where('articles.data.0.section.title', "Section {$primary}")
        ->where('articles.data.0.section.uuid', $this->section->uuid));

    $this->get(route('admin.knowledge-articles.edit', $this->article->uuid))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('article.published_at', '2026-03-04T10:20')
        ->where('article.section_id', $this->section->id)
        ->where('article.section.title', "Section {$primary}")
        ->where('article.translations.0.locale', collect($locales)->sort()->first())
        ->has('article.translations', 2));
})->with('knowledge locales');

test('contextual help index exposes the linked knowledge article', function (array $locales, string $primary) {
    g3TranslateKnowledge($this->section, $this->article, $locales);
    $linked = ContextualHelpEntry::factory()->forKnowledgeArticle($this->article)->create(['page_key' => 'dashboard', 'sort_order' => 1]);
    ContextualHelpEntry::factory()->create(['page_key' => 'accounts', 'sort_order' => 2]);
    foreach ($locales as $locale) {
        $linked->translations()->create(['locale' => $locale, 'title' => "Help {$locale}", 'body' => 'Body']);
    }

    $this->get(route('admin.contextual-help.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('entries.data.0.page_key', 'dashboard')
        ->where('entries.data.0.title', "Help {$primary}")
        ->where('entries.data.0.knowledge_article.slug', 'start')
        ->where('entries.data.0.knowledge_article.title', "Article {$primary}")
        ->where('entries.data.1.title', null)
        ->where('entries.data.1.knowledge_article', null));
})->with('knowledge locales');
