<?php

namespace App\Http\Requests;

use App\Models\Brand;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

class SaveBrandRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        abort_unless($user instanceof User && $user->is_active, 401, 'Unauthenticated.');
        abort_unless($user->isSuperAdmin() || $user->role === 'admin', 403, 'Only administrators can manage brands.');

        return true;
    }

    /** @return array<string, list<string|Unique>> */
    public function rules(): array
    {
        $brand = $this->route('brand');
        $uniqueName = Rule::unique('brands', 'name');
        if ($brand instanceof Brand) {
            $uniqueName->ignore($brand);
        }

        return [
            'name' => [$brand instanceof Brand ? 'sometimes' : 'present', 'required', 'string', 'max:150', $uniqueName],
            'logo' => $this->file('logo') !== null
                ? ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048']
                : ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:65535'],
        ];
    }
}
