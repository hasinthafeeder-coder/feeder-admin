<?php

namespace App\Http\Requests\Meeting;

use Feeder\Core\Services\Meeting\MeetingManagementService;
use Feeder\Core\Support\BusinessTimezone;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMeetingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(MeetingManagementService::PERMISSION_MANAGE) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('scheduled_at')) {
            $this->merge([
                'scheduled_at' => BusinessTimezone::parseWallClockToUtc((string) $this->input('scheduled_at'))
                    ->format('Y-m-d H:i:s'),
            ]);
        }

        if ($this->has('remove_banner')) {
            $this->merge([
                'remove_banner' => filter_var($this->input('remove_banner'), FILTER_VALIDATE_BOOLEAN),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'scheduled_at' => ['required', 'date', 'after:now'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:255'],
            'banner' => ['nullable', 'file', 'extensions:jpg,jpeg,png,webp', 'max:5120'],
            'remove_banner' => ['sometimes', 'boolean'],
        ];
    }
}
