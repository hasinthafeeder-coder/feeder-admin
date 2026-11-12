<?php

namespace App\Http\Requests\Meeting;

use Feeder\Core\Services\Meeting\MeetingExcuseService;
use Illuminate\Foundation\Http\FormRequest;

class StoreMeetingExcuseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(MeetingExcuseService::PERMISSION_MANAGE) ?? false;
    }

    public function rules(): array
    {
        return [
            'company_uuid' => ['required', 'string', 'max:36'],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
