<?php

declare(strict_types=1);

namespace App\Mcp;

/** NUOVO (D41) — risultato di uno strumento: testo per il modello + dati strutturati (anche per le schede MCP Apps). */
final class ToolResult
{
    public function __construct(
        public readonly string $text,
        public readonly array $data = [],
        public readonly bool $isError = false,
    ) {
    }

    public static function error(string $message, array $data = []): self
    {
        return new self($message, $data, true);
    }

    public function toArray(): array
    {
        $text = $this->text;
        if ($this->data && ! $this->isError) {
            $text .= "\n\nDati: ".Fmt::json($this->data);
        }
        $out = ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $this->isError];
        if ($this->data) {
            $out['structuredContent'] = $this->data;
        }

        return $out;
    }
}
