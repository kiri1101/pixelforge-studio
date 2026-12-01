<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGenerationRequest extends FormRequest
{
    private const PROMPT_MAX_BYTES = 16000;

    private const PROMPT_MAX_CODEPOINTS = 4000;

    private const REFERENCE_MAX = 4;

    private const REFERENCE_MAX_LENGTH = 2048;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'prompt' => [
                'bail', 'required', 'string',
                fn (string $attribute, mixed $value, Closure $fail) => strlen((string) $value) > self::PROMPT_MAX_BYTES
                    ? $fail('The prompt is too long.')
                    : null,
                'max:'.self::PROMPT_MAX_CODEPOINTS,
            ],
            'size' => ['bail', 'required', 'string', Rule::in(['1024x1024', '1536x1024', '1024x1536'])],
            'quality' => ['bail', 'required', 'string', Rule::in(['low', 'medium', 'high'])],
            'reference_images' => ['bail', 'nullable', 'array', 'max:'.self::REFERENCE_MAX],
            'reference_images.*' => [
                'bail', 'string', 'max:'.self::REFERENCE_MAX_LENGTH,
                function (string $attribute, mixed $value, Closure $fail) {
                    $parts = parse_url((string) $value);
                    $valid = is_array($parts)
                        && in_array($parts['scheme'] ?? null, ['http', 'https'], true)
                        && ($parts['host'] ?? '') !== '';
                    if (! $valid) {
                        $fail('The reference image must be an http or https URL.');
                    }
                },
            ],
            'client_submission_id' => ['bail', 'required', 'string', 'uuid'],
        ];
    }
}
