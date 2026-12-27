<?php

use App\Http\Resources\Knowledge\PublicKnowledgeSectionResource;
use App\Models\KnowledgeArticle;
use App\Models\KnowledgeSection;

test('a section serialised without its articles loaded lists none', function () {
    $section = KnowledgeSection::factory()->create();
    KnowledgeArticle::factory()->create(['section_id' => $section->id]);

    $data = (new PublicKnowledgeSectionResource($section->fresh()))->resolve(request());

    expect($data['article_count'])->toBe(0)
        ->and($data['articles'])->toBe([]);
});
