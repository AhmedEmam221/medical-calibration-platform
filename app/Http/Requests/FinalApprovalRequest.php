<?php

namespace App\Http\Requests;

use App\Support\ReviewDecision;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FinalApprovalRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', Rule::in(ReviewDecision::ACTIONS)],
            'comments' => [
                'nullable',
                'string',
                'max:5000',
                Rule::requiredIf(fn () => $this->input('decision') === ReviewDecision::ACTION_RETURN),
            ],
        ];
    }
}
