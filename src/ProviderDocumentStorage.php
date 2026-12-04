<?php

declare(strict_types=1);

namespace App;

use RuntimeException;
use UnexpectedValueException;

final class ProviderDocumentStorage
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const RELATIVE_ROOT = 'storage/10.io/csftemp';

    public function __construct(private readonly string $root)
    {
    }

    public function store(array $upload, int $walletId, int $operatorId): string
    {
        if ($walletId <= 0 || $operatorId <= 0) {
            throw new RuntimeException('La sesión no tiene una cartera para recibir el documento.');
        }

        $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK) {
            if (in_array($error, [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION], true)) {
                throw new RuntimeException('No fue posible recibir el documento.');
            }
            throw new UnexpectedValueException(match ($error) {
                UPLOAD_ERR_NO_FILE => 'Selecciona un documento de proveedor.',
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'El documento supera el tamaño permitido.',
                UPLOAD_ERR_PARTIAL => 'El documento llegó incompleto. Vuelve a seleccionarlo.',
                default => 'No fue posible recibir el documento.',
            });
        }

        $source = $upload['tmp_name'] ?? null;
        if (!is_string($source) || !is_uploaded_file($source)) {
            throw new UnexpectedValueException('El archivo no llegó como un documento adjunto válido.');
        }
        $size = filesize($source);
        if ($size === false || $size === 0 || $size > self::MAX_BYTES) {
            throw new UnexpectedValueException('El documento debe tener contenido y pesar como máximo 10 MB.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($source);
        $extension = match ($mime) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => throw new UnexpectedValueException('Selecciona un documento PDF o una imagen JPG o PNG.'),
        };

        if (!is_dir($this->root) && !@mkdir($this->root, 0700, true) && !is_dir($this->root)) {
            throw new RuntimeException('No fue posible preparar la carpeta de documentos de proveedor.');
        }
        $root = realpath($this->root);
        if ($root === false) {
            throw new RuntimeException('No fue posible resolver la carpeta de documentos de proveedor.');
        }
        $name = date('Ymd-His') . '-' . bin2hex(random_bytes(16)) . '.' . $extension;
        $absolutePath = $root . DIRECTORY_SEPARATOR . $name;
        if (!@move_uploaded_file($source, $absolutePath)) {
            throw new RuntimeException('No fue posible guardar el documento de proveedor.');
        }
        return self::RELATIVE_ROOT . '/' . $name;
    }

    /** @return array{name: string, stream: resource, mime: string}|null */
    public function open(string $path): ?array
    {
        $file = $this->resolveFile($path);
        if ($file === null) {
            return null;
        }
        $stream = @fopen($file, 'rb');
        if ($stream === false) {
            throw new RuntimeException('No fue posible abrir el documento.');
        }
        $name = basename($file);
        $mime = match (pathinfo($name, PATHINFO_EXTENSION)) {
            'pdf' => 'application/pdf',
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
        };
        return ['name' => $name, 'stream' => $stream, 'mime' => $mime];
    }

    public function delete(string $path): bool
    {
        $file = $this->resolveFile($path);
        if ($file === null) {
            return false;
        }
        if (!@unlink($file)) {
            clearstatcache(true, $file);
            if (!file_exists($file)) {
                return false;
            }
            throw new RuntimeException('No fue posible eliminar el documento.');
        }
        return true;
    }

    private function resolveFile(string $path): ?string
    {
        $root = realpath($this->root);
        $path = DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
        $prefix = self::RELATIVE_ROOT . '/';
        $absolutePrefix = $root === false ? null : str_replace(DIRECTORY_SEPARATOR, '/', $root) . '/';
        if ($absolutePrefix !== null && str_starts_with($path, $absolutePrefix)) {
            $prefix = $absolutePrefix;
        }
        $name = substr($path, strlen($prefix));
        if (!str_starts_with($path, $prefix)
            || !preg_match('/^\d{8}-\d{6}-[a-f0-9]{32}\.(?:pdf|jpg|png)$/D', $name)) {
            throw new UnexpectedValueException('La ruta debe identificar un archivo guardado en csftemp.');
        }
        if ($root === false) {
            return null;
        }
        $candidate = $root . DIRECTORY_SEPARATOR . $name;
        $resolved = realpath($candidate);
        if ($resolved === false || dirname($resolved) !== $root || is_link($candidate) || !is_file($resolved)) {
            return null;
        }
        return $resolved;
    }
}
