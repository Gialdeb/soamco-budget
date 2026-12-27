<?php

use App\Data\Communication\ComposedCommunicationData;
use App\Enums\CommunicationChannelEnum;
use App\Http\Resources\Admin\ManualCommunicationDispatchResultResource;
use App\Http\Resources\Admin\ManualCommunicationPreviewResource;
use App\Models\CommunicationTemplate;
use App\Models\OutboundMessage;

test('channel labels fall back to the translation key when no translation exists', function () {
    app('translator')->setFallback('zz');
    app()->setLocale('zz');
    $key = 'admin.communication_composer.channels.mail';

    $message = new OutboundMessage(['channel' => CommunicationChannelEnum::MAIL]);
    $result = (new ManualCommunicationDispatchResultResource(['messages' => [$message]]))->resolve(request());

    $composed = (new ReflectionClass(ComposedCommunicationData::class))->newInstanceWithoutConstructor();
    foreach (['channel' => CommunicationChannelEnum::MAIL, 'template' => new CommunicationTemplate, 'subject' => null, 'title' => null, 'body' => 'Body', 'ctaLabel' => null, 'ctaUrl' => null] as $property => $value) {
        (new ReflectionProperty($composed, $property))->setValue($composed, $value);
    }
    $preview = (new ManualCommunicationPreviewResource([
        'category' => [], 'sample_recipient' => [], 'recipient_count' => 1, 'locale' => [], 'content_mode' => 'template',
        'previews' => [['composed' => $composed, 'context' => []]],
    ]))->resolve(request());

    expect($result['messages'][0]['channel_label'])->toBe($key)
        ->and($preview['previews'][0]['channel']['label'])->toBe($key)
        ->and($preview['previews'][0]['presentation']['layout'])->toBe('mail');
});
