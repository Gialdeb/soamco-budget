<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\Settings\ProfileUpdateRequest;

/**
 * The web rules, reading the name keys sent by the mobile app.
 */
class UpdateProfileRequest extends ProfileUpdateRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['first_name' => 'name', 'last_name' => 'surname'] as $from => $to) {
            if ($this->has($from)) {
                $this->merge([$to => $this->input($from)]);
            }
        }

        parent::prepareForValidation();
    }
}
