<?php

declare(strict_types=1);

namespace App\Mcp;

use Closure;

/** NUOVO (D41) — uno strumento dell'Assistente AI. */
final class Tool
{
    /**
     * @param  array<string, mixed>  $input  JSON Schema dei parametri
     * @param  Closure(Api, array): ToolResult  $handler
     * @param  string|null  $ui  risorsa ui:// della scheda interattiva (MCP Apps), se c'è
     * @param  list<string>  $perms  permessi richiesti (se mancano lo strumento non compare)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly array $input,
        public readonly Closure $handler,
        public readonly bool $readOnly = true,
        public readonly bool $destructive = false,
        public readonly ?string $ui = null,
        public readonly array $perms = [],
        public readonly bool $appOnly = false,
    ) {
    }

    public function definition(bool $withUi): array
    {
        $d = [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $this->input + ['type' => 'object'],
            'annotations' => [
                'title' => $this->title,
                'readOnlyHint' => $this->readOnly,
                // regola delle directory: chi modifica dati è «destructive» (Claude chiede sempre il permesso)
                'destructiveHint' => ! $this->readOnly || $this->destructive,
                'idempotentHint' => $this->readOnly,
                'openWorldHint' => false,
            ],
        ];
        if ($withUi && $this->ui && Ui::exists($this->ui)) {
            $d['_meta'] = ['ui' => ['resourceUri' => $this->ui, 'visibility' => $this->appOnly ? ['app'] : ['model', 'app']], 'ui/resourceUri' => $this->ui];
        }

        return $d;
    }
}
