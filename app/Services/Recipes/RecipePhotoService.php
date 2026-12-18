<?php

namespace App\Services\Recipes;

use App\Models\Recipe;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Stores a recipe photo on the private `recipes` disk, resized and re-encoded as JPEG
 * so it is small enough for the app's offline cache. Re-encoding also strips metadata.
 */
class RecipePhotoService
{
    public const MAX_SIDE = 1024;

    public const QUALITY = 78;

    public function store(Recipe $recipe, UploadedFile $file): void
    {
        $bytes = $this->resize((string) file_get_contents($file->getRealPath()));
        $path = 'recipes/'.$recipe->id.'-'.bin2hex(random_bytes(6)).'.jpg';

        $disk = Storage::disk('recipes');
        $disk->put($path, $bytes);
        $this->remove($recipe);
        $recipe->forceFill(['photo_path' => $path])->save();
    }

    public function remove(Recipe $recipe): void
    {
        if ($recipe->photo_path !== null) {
            Storage::disk('recipes')->delete($recipe->photo_path);
        }
    }

    private function resize(string $bytes): string
    {
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            throw new RuntimeException('unreadable image');
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, self::MAX_SIDE / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagejpeg($dst, null, self::QUALITY);

        return (string) ob_get_clean();
    }
}
