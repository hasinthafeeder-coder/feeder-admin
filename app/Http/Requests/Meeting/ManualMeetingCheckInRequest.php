<?php

namespace App\Http\Requests\Meeting;

use Feeder\Core\Services\Meeting\MeetingCheckInService;
use Illuminate\Foundation\Http\FormRequest;

class ManualMeetingCheckInRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(MeetingCheckInService::PERMISSION_CHECK_IN) ?? false;
    }

    public function rules(): array
    {
        return [
            'meeting_uuid' => ['required', 'string', 'size:10'],
            'reseller' => ['required', 'string', 'max:190'],
        ];
    }
}
