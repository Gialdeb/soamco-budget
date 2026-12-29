<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\Settings\StorePushDeviceTokenRequest;

/**
 * The web rules, for the tokens of the mobile app.
 */
class StorePushTokenRequest extends StorePushDeviceTokenRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'platform' => ['required', 'string', 'in:android,ios'],
            'device_identifier' => ['required', 'string', 'max:120'],
        ];
    }
}
