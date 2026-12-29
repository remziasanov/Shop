<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Cart\QuickOrderFile;
use Illuminate\Foundation\Http\FormRequest;

/**
 * QO-03: the size is checked here; the type is told by the content in {@see QuickOrderFile}, never by the extension.
 */
class QuickOrderFileRequest extends FormRequest
{
    protected $redirectRoute = 'quick-order';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['file' => ['required', 'file', 'max:'.QuickOrderFile::MAX_KILOBYTES]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'file.required' => __('b2b.quick.errors.file_required'),
            'file.max' => __('b2b.quick.errors.file_too_big'),
            'file.uploaded' => __('b2b.quick.errors.file_too_big'),
        ];
    }
}
