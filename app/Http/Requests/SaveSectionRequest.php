<?php

namespace App\Http\Requests;

use App\Models\Installation;
use App\Models\Section;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;

class SaveSectionRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40', Rule::unique(Section::class)->ignore($this->route('section'))],
            'paths' => ['required', 'array'],
            'paths.*' => ['bail', 'string', 'distinct', $this->availableFolder(...)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.unique' => 'There is already a section with this name.',
            'paths.required' => 'Choose at least one project.',
        ];
    }

    /**
     * Fail when the folder is new and missing, or already shown in another tab.
     */
    private function availableFolder(string $attribute, mixed $path, Closure $fail): void
    {
        $installation = Installation::query()->with('section')->firstWhere('path', $path);

        if ($installation === null) {
            if (! File::isDirectory($path)) {
                $fail("{$path} does not exist.");
            }

            return;
        }

        if ($installation->section_id === null || $installation->section_id !== $this->route('section')?->id) {
            $fail(basename($path).' is already in '.($installation->section->name ?? 'Laravel sites').'.');
        }
    }
}
