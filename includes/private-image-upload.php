<?php

function private_image_upload(array $file, string $label): ?array
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) return null;

    $path = $file['tmp_name'] ?? '';
    if ($error !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path) || filesize($path) > 2 * 1024 * 1024) {
        throw new InvalidArgumentException("Upload a $label of up to 2 MB.");
    }

    $image = @getimagesize($path);
    $mime = $image['mime'] ?? '';
    if (!in_array($mime, ['image/jpeg', 'image/png'], true) || $image[0] > 6000 || $image[1] > 6000) {
        throw new InvalidArgumentException("$label must be a JPEG or PNG image up to 6,000 pixels on each side.");
    }

    $contents = file_get_contents($path);
    if ($contents === false) throw new InvalidArgumentException("$label could not be read.");
    return [$mime, $contents];
}
