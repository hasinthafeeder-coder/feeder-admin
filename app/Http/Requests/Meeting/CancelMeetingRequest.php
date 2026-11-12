<?php

namespace App\Http\Requests\Meeting;

use Feeder\Core\Services\Meeting\MeetingManagementService;
use Illuminate\Foundation\Http\FormRequest;

class CancelMeetingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(MeetingManagementService::PERMISSION_MANAGE) ?? false;
    }

    public function rules(): array
    {
        return [
            'cancel_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
