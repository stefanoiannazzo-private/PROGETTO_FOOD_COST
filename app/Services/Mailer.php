<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Invio email (port di services/mailer.ts).
 * - Con MAIL_MAILER=smtp (produzione, es. smtps.aruba.it:465) i messaggi partono dal server di posta.
 * - Altrimenti sono scritti in storage/app/outbox (sviluppo locale), mai inviati.
 */
final class Mailer
{
    public static function configured(): bool
    {
        return config('mail.default') === 'smtp' && (string) config('mail.mailers.smtp.host') !== '';
    }

    /**
     * @return 'sent'|'outbox'
     * NUOVO (D40): $opts['button'] = ['label' => …, 'url' => …] aggiunge una versione HTML con un pulsante (il testo semplice resta).
     * NUOVO (D45): $opts['attachments'] = [['name' => 'menu.pdf', 'data' => bytes, 'mime' => 'application/pdf'], …]
     * NUOVO (D57): $opts['reply_to'] = ['email' => …, 'name' => …] e $opts['cc'] = email in copia.
     */
    public static function send(string $to, string $subject, string $body, array $opts = []): string
    {
        $html = isset($opts['button']) ? self::html($body, $opts['button']['label'], $opts['button']['url']) : null;
        $files = array_values(array_filter($opts['attachments'] ?? [], fn ($a) => isset($a['name'], $a['data']) && $a['data'] !== ''));
        $replyTo = $opts['reply_to'] ?? null;
        $cc = $opts['cc'] ?? null;
        if (self::configured()) {
            try {
                Mail::send([], [], function ($m) use ($to, $subject, $body, $html, $files, $replyTo, $cc) {
                    $m->to($to)->subject($subject);
                    if ($replyTo) {
                        $m->replyTo($replyTo['email'], $replyTo['name'] ?? null);
                    }
                    if ($cc) {
                        $m->cc($cc);
                    }
                    if ($html !== null) {
                        $m->html($html)->text($body);
                    } else {
                        $m->text($body);
                    }
                    foreach ($files as $f) {
                        $m->attachData($f['data'], $f['name'], ['mime' => $f['mime'] ?? 'application/octet-stream']);
                    }
                });
            } catch (\Throwable $e) {
                self::log($to, $subject, 'failed', $e->getMessage());
                throw $e;
            }
            self::log($to, $subject, 'sent', null);

            return 'sent';
        }
        self::log($to, $subject, 'outbox', null);
        $dir = storage_path('app/outbox');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $stamp = str_replace([':', '.'], '-', gmdate('Y-m-d\TH:i:s').'.'.substr((string) microtime(), 2, 3).'Z');
        $file = $dir.'/'.$stamp.'-'.preg_replace('/[^a-z0-9@.]/i', '_', $to).'.eml';
        $list = $files ? "\n--- Allegati ---\n".implode("\n", array_map(fn ($f) => $f['name'].' ('.strlen($f['data']).' byte)', $files))."\n" : '';
        $extra = ($replyTo ? "Reply-To: {$replyTo['email']}\n" : '').($cc ? "Cc: {$cc}\n" : '');
        file_put_contents($file, "To: {$to}\n{$extra}Subject: {$subject}\nContent-Type: text/plain; charset=utf-8\n\n{$body}\n".($html !== null ? "\n--- HTML ---\n{$html}\n" : '').$list);
        @chmod($file, 0600);
        foreach ($files as $i => $f) {
            $att = substr($file, 0, -4).'-'.($i + 1).'-'.preg_replace('/[^a-z0-9.-]/i', '_', $f['name']);
            file_put_contents($att, $f['data']);
            @chmod($att, 0600);
        }

        return 'outbox';
    }

    /** NUOVO (D44) — registro delle email (90 giorni): mai bloccante. */
    private static function log(string $to, string $subject, string $status, ?string $error): void
    {
        try {
            DB::table('mail_log')->insert([
                'id' => (string) Str::uuid(), 'to_email' => mb_substr(mb_strtolower($to), 0, 190), 'subject' => mb_substr($subject, 0, 255),
                'status' => $status, 'error' => $error !== null ? mb_substr($error, 0, 500) : null, 'created_at' => \App\Support\Clock::now(),
            ]);
        } catch (\Throwable) {
        }
    }

    public static function prune(): void
    {
        DB::table('mail_log')->where('created_at', '<', \App\Support\Clock::plusSeconds(-90 * 86400))->delete();
    }

    /** Email semplice con il testo e un pulsante nei colori del portale. */
    private static function html(string $body, string $label, string $url): string
    {
        $e = fn (string $v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $lines = array_filter(explode("\n", $body), fn ($l) => trim($l) !== '' && trim($l) !== $url);
        $paras = implode('', array_map(fn ($l) => '<p style="margin:0 0 12px">'.$e($l).'</p>', $lines));

        return '<!doctype html><html lang="it"><body style="margin:0;padding:24px;background:#f5f3ef;font-family:Arial,Helvetica,sans-serif;color:#222">'
            .'<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:12px;padding:28px;border:1px solid #e6e1d8">'
            .'<div style="font-size:20px;font-weight:bold;color:#0f5c3a;margin-bottom:16px">Ricetta <span style="color:#ef7d1a">Quadra</span></div>'
            .'<div style="font-size:15px;line-height:1.5">'.$paras.'</div>'
            .'<p style="margin:20px 0 8px"><a href="'.$e($url).'" style="display:inline-block;background:#b5441c;color:#fff;text-decoration:none;font-weight:bold;padding:12px 22px;border-radius:8px">'.$e($label).'</a></p>'
            .'<p style="font-size:12px;color:#777;margin:16px 0 0">Se il pulsante non funziona, apri questo indirizzo: '.$e($url).'</p>'
            .'</div></body></html>';
    }
}
