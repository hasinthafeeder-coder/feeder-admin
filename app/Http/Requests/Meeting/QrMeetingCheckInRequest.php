<?php

namespace App\Http\Requests\Meeting;

use Feeder\Core\Services\Meeting\MeetingCheckInService;
use Illuminate\Foundation\Http\FormRequest;

class QrMeetingCheckInRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(MeetingCheckInService::PERMISSION_CHECK_IN) ?? false;
    }

    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'size:64', 'regex:/^[a-fA-F0-9]{64}$/'],
        ];
    }
}
