<?php

namespace App\Services;

use App\Models\Brand;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class BrandService
{
    public function create(array $data): Brand
    {
        return $this->saveWithLogo($data, fn (array $fields): Brand => Brand::create($fields));
    }

    public function update(Brand $brand, array $data): Brand
    {
        return $this->saveWithLogo($data, function (array $fields) use ($brand): Brand {
            $brand->update($fields);

            return $brand;
        });
    }

    /** @param Closure(array): Brand $save */
    private function saveWithLogo(array $data, Closure $save): Brand
    {
        $logo = $data['logo'] ?? null;
        $path = null;

        try {
            if ($logo instanceof UploadedFile) {
                $storedPath = $logo->store('brand-logos', 'public');
                abort_if($storedPath === false, 500, 'The company logo could not be saved.');
                $path = $storedPath;
                $data['logo'] = route('brand-logos.show', ['filename' => basename($path)], absolute: false);
            }

            return DB::transaction(fn (): Brand => $save($data));
        } catch (Throwable $failure) {
            if ($path !== null) {
                Storage::disk('public')->delete($path);
            }

            throw $failure;
        }
    }
}
