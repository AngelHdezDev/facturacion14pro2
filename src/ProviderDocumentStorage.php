<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class ProviderDocumentStorage
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(private readonly string $root)
    {
    }

    public function store(array $upload, int $walletId, int $operatorId): void
    {
        if ($walletId <= 0 || $operatorId <= 0) {
            throw new RuntimeException('La sesión no tiene una cartera para recibir el documento.');
        }

        $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException(match ($error) {
                UPLOAD_ERR_NO_FILE => 'Selecciona un documento de proveedor.',
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'El documento supera el tamaño permitido.',
                UPLOAD_ERR_PARTIAL => 'El documento llegó incompleto. Vuelve a seleccionarlo.',
                default => 'No fue posible recibir el documento.',
            });
        }

        $source = $upload['tmp_name'] ?? null;
        if (!is_string($source) || !is_uploaded_file($source)) {
            throw new RuntimeException('El archivo no llegó como un documento adjunto válido.');
        }
        $size = filesize($source);
        if ($size === false || $size === 0 || $size > self::MAX_BYTES) {
            throw new RuntimeException('El documento debe tener contenido y pesar como máximo 10 MB.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($source);
        $extension = match ($mime) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => throw new RuntimeException('Selecciona un documento PDF o una imagen JPG o PNG.'),
        };

        $directory = $this->root . '/cartera-' . $walletId . '/usuario-' . $operatorId;
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('No fue posible preparar la carpeta de documentos de proveedor.');
        }
        $name = date('Ymd-His') . '-' . bin2hex(random_bytes(16)) . '.' . $extension;
        if (!@move_uploaded_file($source, $directory . '/' . $name)) {
            throw new RuntimeException('No fue posible guardar el documento de proveedor.');
        }
    }
}
