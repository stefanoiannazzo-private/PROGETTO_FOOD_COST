<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\AppError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * NUOVO (D51) — Foto del piatto pronto.
 * Ogni foto diventa un JPEG 4:3 (tagliato al centro, al massimo 1200×900) in storage/app/photos.
 * Le foto dei modelli si possono anche generare con l'AI (OpenAI Images), se è configurata la chiave.
 */
final class DishPhotos
{
    public const W = 1200;

    public const H = 900;

    public static function aiEnabled(): bool
    {
        return (string) config('foodcost.dish_ai.key') !== '';
    }

    /** Legge un file caricato e lo normalizza. */
    public static function fromUpload(?UploadedFile $file): string
    {
        if (! $file || ! $file->isValid()) {
            throw AppError::badRequest('bad_image', 'Scegli una foto (JPG, PNG o WebP).');
        }
        if ($file->getSize() > (int) config('foodcost.photo_max_bytes')) {
            throw AppError::badRequest('bad_image', 'La foto è troppo grande: al massimo 8 MB.');
        }

        return self::normalize((string) file_get_contents($file->getRealPath()));
    }

    /** JPEG 4:3 tagliato al centro, al massimo 1200×900 (le foto più piccole restano della loro misura). */
    public static function normalize(string $bytes): string
    {
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw AppError::badRequest('bad_image', 'Formato non riconosciuto: usa una foto JPG, PNG o WebP.');
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w < 400 || $h < 300) {
            throw AppError::badRequest('bad_image', 'La foto è troppo piccola: serve almeno 400×300 pixel.');
        }
        if ($w > 9000 || $h > 9000) {
            throw AppError::badRequest('bad_image', 'La foto è troppo grande in pixel.');
        }
        if (! function_exists('imagecreatefromstring')) {
            if ($info[2] !== IMAGETYPE_JPEG) {
                throw AppError::badRequest('bad_image', 'Su questo server la foto va caricata in JPG.');
            }

            return $bytes;
        }
        $src = @imagecreatefromstring($bytes);
        if (! $src) {
            throw AppError::badRequest('bad_image', 'Foto danneggiata o non leggibile.');
        }
        // ritaglio 4:3 al centro
        if ($w * 3 > $h * 4) {
            $cw = (int) round($h * 4 / 3);
            $ch = $h;
        } else {
            $cw = $w;
            $ch = (int) round($w * 3 / 4);
        }
        $cx = (int) floor(($w - $cw) / 2);
        $cy = (int) floor(($h - $ch) / 2);
        $tw = min(self::W, $cw);
        $th = (int) round($tw * 3 / 4);
        $dst = imagecreatetruecolor($tw, $th);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $tw, $th, $cw, $ch);
        ob_start();
        imagejpeg($dst, null, 84);
        $out = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        return $out;
    }

    /** Salva il JPEG e restituisce il percorso relativo a storage/app. */
    public static function store(string $jpeg, string $prefix): string
    {
        $dir = storage_path('app/photos');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $rel = 'photos/'.$prefix.'-'.Str::uuid().'.jpg';
        if (@file_put_contents(storage_path('app/'.$rel), $jpeg) === false) {
            throw new \RuntimeException('Impossibile salvare la foto.');
        }

        return $rel;
    }

    public static function delete(?string $rel): void
    {
        if ($rel && str_starts_with($rel, 'photos/')) {
            @unlink(storage_path('app/'.$rel));
        }
    }

    public static function response(?string $rel)
    {
        if (! $rel || ! is_file(storage_path('app/'.$rel))) {
            throw AppError::notFound('Foto');
        }

        return response()->file(storage_path('app/'.$rel), [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Descrizione per il generatore: piatto pronto, foto realistica, niente persone, testo o marchi. */
    public static function prompt(string $title, ?string $description, array $ingredients, string $course): string
    {
        $ing = implode(', ', array_slice($ingredients, 0, 12));

        return "Realistic professional food photograph of the Italian dish \"{$title}\" ({$course}), ready to be served."
            .($description ? " Description: {$description}." : '')
            .($ing !== '' ? " Main ingredients: {$ing}." : '')
            .' One portion plated on a simple white ceramic plate (pizza on a wooden peel or plate, desserts in a glass or on a small plate as appropriate),'
            .' rustic wooden trattoria table, soft natural daylight from the side, 45-degree angle, shallow depth of field, appetizing and authentic, not over-styled.'
            .' No people, no hands, no text, no logos, no brand packaging, no watermark.';
    }

    /** Genera la foto con l'AI e la restituisce già normalizzata. */
    public static function generate(string $prompt): string
    {
        if (! self::aiEnabled()) {
            throw AppError::badRequest('ai_disabled', 'La generazione delle foto con l’AI non è configurata (manca la chiave del servizio).');
        }
        $res = Http::withToken((string) config('foodcost.dish_ai.key'))
            ->timeout((int) config('foodcost.dish_ai.timeout'))->connectTimeout(10)->acceptJson()
            ->post((string) config('foodcost.dish_ai.url'), [
                'model' => (string) config('foodcost.dish_ai.model'),
                'prompt' => $prompt,
                'size' => '1536x1024',
                'quality' => (string) config('foodcost.dish_ai.quality'),
                'output_format' => 'jpeg',
                'n' => 1,
            ]);
        if (! $res->successful()) {
            $msg = (string) ($res->json('error.message') ?? '');
            throw AppError::badRequest('ai_failed', match (true) {
                $res->status() === 401 => 'Chiave del servizio di immagini non valida.',
                $res->status() === 429 => str_contains($msg, 'quota') || str_contains($msg, 'billing') ? 'Credito del servizio di immagini esaurito.' : 'Servizio di immagini occupato: riprova tra un minuto.',
                $res->status() === 400 && str_contains(strtolower($msg), 'safety') => 'Il servizio ha rifiutato questa richiesta: prova a cambiare la descrizione.',
                default => 'Servizio di immagini non disponibile (errore '.$res->status().').',
            });
        }
        $b64 = (string) ($res->json('data.0.b64_json') ?? '');
        $bytes = $b64 !== '' ? base64_decode($b64, true) : false;
        if ($bytes === false || $bytes === '') {
            throw AppError::badRequest('ai_failed', 'Il servizio di immagini non ha restituito una foto.');
        }

        return self::normalize($bytes);
    }
}
