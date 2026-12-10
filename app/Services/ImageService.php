<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use App\Events\ImageUploaded;

class ImageService
{
    /**
     * Redimensionne et enregistre une image téléchargée
     *
     * @param UploadedFile $image
     * @param string $path
     * @param int $width
     * @param int $height
     * @return string Le chemin de l'image enregistrée
     */
    public function resizeAndSaveImage(UploadedFile $image, string $path = 'profile_images', int $width = 300, int $height = 300): string
    {
        // S'assurer que le répertoire existe
        $this->ensureDirectoryExists($path);
        
        // Générer un nom de fichier unique
        $filename = uniqid('img_') . '.' . $image->getClientOriginalExtension();
        $fullPath = $path . '/' . $filename;

        // Si l'extension GD n'est pas disponible, enregistrer l'image originale sans traitement
        if (!extension_loaded('gd')) {
            Storage::disk('public')->putFileAs($path, $image, $filename);
            event(new ImageUploaded($fullPath));
            return $fullPath;
        }
        
        // Créer une image à partir du fichier téléchargé
        $sourceImage = $this->createImageFromFile($image);
        
        if (!$sourceImage) {
            // Si l'image ne peut pas être créée, enregistrer l'original
            Storage::disk('public')->putFileAs($path, $image, $filename);
            event(new ImageUploaded($fullPath));
            return $fullPath;
        }
        
        // Obtenir les dimensions de l'image source
        $sourceWidth = imagesx($sourceImage);
        $sourceHeight = imagesy($sourceImage);
        
        // Créer une nouvelle image avec les dimensions souhaitées
        $targetImage = imagecreatetruecolor($width, $height);
        
        // Préserver la transparence pour les PNG
        if ($image->getClientOriginalExtension() == 'png') {
            imagealphablending($targetImage, false);
            imagesavealpha($targetImage, true);
            $transparent = imagecolorallocatealpha($targetImage, 255, 255, 255, 127);
            imagefilledrectangle($targetImage, 0, 0, $width, $height, $transparent);
        }
        
        // Redimensionner l'image
        imagecopyresampled(
            $targetImage, $sourceImage,
            0, 0, 0, 0,
            $width, $height, $sourceWidth, $sourceHeight
        );
        
        // Enregistrer l'image redimensionnée
        $storagePath = Storage::disk('public')->path($fullPath);
        $this->saveImage($targetImage, $storagePath, $image->getClientOriginalExtension());
        
        // Libérer la mémoire
        imagedestroy($sourceImage);
        imagedestroy($targetImage);
        
        // Déclencher l'événement de synchronisation
        event(new ImageUploaded($fullPath));
        
        return $fullPath;
    }
    
    /**
     * Crée une ressource d'image à partir d'un fichier téléchargé
     *
     * @param UploadedFile $file
     * @return resource|false
     */
    private function createImageFromFile(UploadedFile $file)
    {
        // Sécurité : si GD n'est pas chargé, on ne tente pas de créer une ressource image
        if (!extension_loaded('gd')) {
            return false;
        }
        $extension = strtolower($file->getClientOriginalExtension());
        $path = $file->getPathname();
        
        switch ($extension) {
            case 'jpg':
            case 'jpeg':
                return @imagecreatefromjpeg($path);
            case 'png':
                return @imagecreatefrompng($path);
            case 'gif':
                return @imagecreatefromgif($path);
            case 'webp':
                return function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false;
            default:
                return false;
        }
    }
    
    /**
     * Enregistre une ressource d'image dans un fichier
     *
     * @param resource $image
     * @param string $path
     * @param string $extension
     * @return bool
     */
    private function saveImage($image, string $path, string $extension): bool
    {
        $extension = strtolower($extension);
        
        switch ($extension) {
            case 'jpg':
            case 'jpeg':
                return imagejpeg($image, $path, 85); // 85% de qualité
            case 'png':
                return imagepng($image, $path, 8); // Compression 8 (0-9)
            case 'gif':
                return imagegif($image, $path);
            default:
                return false;
        }
    }
    
    /**
     * S'assure que le répertoire existe
     *
     * @param string $path
     * @return void
     */
    private function ensureDirectoryExists(string $path): void
    {
        $fullPath = Storage::disk('public')->path($path);
        
        if (!file_exists($fullPath)) {
            mkdir($fullPath, 0755, true);
        }
    }
    
    /**
     * Enregistre une photo d'élève en portrait, compressée pour rester sous 2 Mo.
     */
    public function savePortraitPhoto(UploadedFile $image, string $path = 'profile_images'): string
    {
        $this->ensureDirectoryExists($path);

        $filename = uniqid('img_') . '.jpg';
        $fullPath = $path . '/' . $filename;

        if (!extension_loaded('gd')) {
            Storage::disk('public')->putFileAs($path, $image, $filename);
            event(new ImageUploaded($fullPath));

            return $fullPath;
        }

        $sourceImage = $this->createImageFromFile($image);
        if (!$sourceImage) {
            Storage::disk('public')->putFileAs($path, $image, $filename);
            event(new ImageUploaded($fullPath));

            return $fullPath;
        }

        $sourceImage = $this->applyExifOrientation($sourceImage, $image);
        $sourceImage = $this->cropCenterToPortrait($sourceImage);
        $sourceImage = $this->scaleDown($sourceImage, 1200);

        $storagePath = Storage::disk('public')->path($fullPath);
        $quality = 85;
        do {
            imagejpeg($sourceImage, $storagePath, $quality);
            $size = file_exists($storagePath) ? filesize($storagePath) : 0;
            $quality -= 8;
        } while ($size > 2 * 1024 * 1024 && $quality >= 45);

        imagedestroy($sourceImage);
        event(new ImageUploaded($fullPath));

        return $fullPath;
    }

    /**
     * Redresse la photo selon l'orientation EXIF (photos de téléphone).
     *
     * @param \GdImage|resource $image
     * @return \GdImage|resource
     */
    private function applyExifOrientation($image, UploadedFile $file)
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if (!in_array($extension, ['jpg', 'jpeg'], true) || !function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($file->getPathname());
        $orientation = (int) ($exif['Orientation'] ?? 1);
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => null,
        };

        if ($angle === null) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);
        if ($rotated === false) {
            return $image;
        }

        imagedestroy($image);

        return $rotated;
    }

    /**
     * Recadre au centre en portrait 3:4 lorsque la photo est carrée ou en paysage.
     *
     * @param \GdImage|resource $image
     * @return \GdImage|resource
     */
    private function cropCenterToPortrait($image)
    {
        $width = imagesx($image);
        $height = imagesy($image);
        if ($width <= 0 || $height <= 0) {
            return $image;
        }

        $targetRatio = 3 / 4;
        if (($width / $height) <= $targetRatio) {
            return $image;
        }

        $cropWidth = max(1, min($width, (int) round($height * $targetRatio)));
        $x = (int) floor(($width - $cropWidth) / 2);
        $cropped = imagecreatetruecolor($cropWidth, $height);
        $white = imagecolorallocate($cropped, 255, 255, 255);
        imagefilledrectangle($cropped, 0, 0, $cropWidth, $height, $white);
        imagecopy($cropped, $image, 0, 0, $x, 0, $cropWidth, $height);
        imagedestroy($image);

        return $cropped;
    }

    /**
     * Réduit la hauteur maximale sans déformer la photo.
     *
     * @param \GdImage|resource $image
     * @return \GdImage|resource
     */
    private function scaleDown($image, int $maxHeight)
    {
        $width = imagesx($image);
        $height = imagesy($image);
        if ($height <= $maxHeight || $height <= 0) {
            return $image;
        }

        $newHeight = $maxHeight;
        $newWidth = max(1, (int) round($width * ($maxHeight / $height)));
        $resized = imagecreatetruecolor($newWidth, $newHeight);
        $white = imagecolorallocate($resized, 255, 255, 255);
        imagefilledrectangle($resized, 0, 0, $newWidth, $newHeight, $white);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imagedestroy($image);

        return $resized;
    }

    /**
     * Supprime une image du stockage
     *
     * @param string|null $path
     * @return bool
     */
    public function deleteImage(?string $path): bool
    {
        if (empty($path)) {
            return false;
        }
        
        return Storage::disk('public')->delete($path);
    }
    
    /**
     * Synchronise une image vers public/storage pour XAMPP
     *
     * @param string $path
     * @return bool
     */
    private function syncImageToPublic(string $path): bool
    {
        $sourceFile = Storage::disk('public')->path($path);
        $targetFile = public_path('storage/' . $path);
        
        // Créer le dossier cible s'il n'existe pas
        $targetDir = dirname($targetFile);
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }
        
        // Copier le fichier
        if (file_exists($sourceFile)) {
            return copy($sourceFile, $targetFile);
        }
        
        return false;
    }
}