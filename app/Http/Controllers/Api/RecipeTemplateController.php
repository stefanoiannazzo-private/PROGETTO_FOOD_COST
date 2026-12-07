<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\RecipeTemplates;
use App\Support\AppError;
use App\Support\Clock;
use App\Support\Validation\S;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** NUOVO (D50) — Catalogo di ricette modello (locale) e gestione del catalogo (superadmin). */
class RecipeTemplateController extends Controller
{
    /* ------------------------------------------------------------------ locale */

    public function index(Request $req)
    {
        $ctx = $this->requireCompany($req, 'recipes.read');
        $q = $this->parseQuery($req, S::object([
            'q' => S::string()->trim()->max(100)->optional(),
            'course' => S::string()->trim()->max(60)->optional(),
            'segment' => S::string()->trim()->max(30)->optional(),
            'sort' => S::enum(['coverage', 'name'])->default('coverage'),
        ]));

        return [
            'data' => RecipeTemplates::catalog($ctx->companyId(), $q),
            'courses' => DB::table('recipe_templates')->where('status', 'published')->distinct()->orderBy('course')->pluck('course')->all(),
            'segments' => RecipeTemplates::SEGMENTS,
        ];
    }

    public function show(Request $req, string $id)
    {
        $ctx = $this->requireCompany($req, 'recipes.read');
        $q = $this->parseQuery($req, S::object(['portions' => S::decOpt(['gt' => 0, 'label' => 'Le porzioni'])]));

        return RecipeTemplates::detail($ctx->companyId(), RecipeTemplates::find($this->uuid($id)), $q['portions'] ?? null);
    }

    public function use(Request $req, string $id)
    {
        $ctx = $this->requireCompany($req, 'recipes.manage');
        $b = $this->parseBody($req, S::object(['portions' => S::decOpt(['gt' => 0, 'label' => 'Le porzioni'])]));

        return RecipeTemplates::use($ctx, RecipeTemplates::find($this->uuid($id)), $b['portions'] ?? null);
    }

    public function resolveSlot(Request $req, string $id)
    {
        $ctx = $this->requireCompany($req, 'recipes.manage');
        $b = $this->parseBody($req, S::object(['ingredientId' => S::uuid()->nullable()->optional()]));

        return RecipeTemplates::resolve($ctx, $this->uuid($id), $b['ingredientId'] ?? null);
    }

    public function propose(Request $req)
    {
        $ctx = $this->requireCompany($req, 'recipes.manage');
        $b = $this->parseBody($req, S::object([
            'recipeId' => S::uuid(),
            'note' => S::optText(1000),
            'videoUrl' => S::optText(500),
        ]));

        return RecipeTemplates::propose($ctx, $b['recipeId'], $b['note'] ?? null, self::video($b['videoUrl'] ?? null));
    }

    public function proposals(Request $req)
    {
        $ctx = $this->requireCompany($req, 'recipes.read');
        $rows = DB::table('recipe_templates')->where('source_company_id', $ctx->companyId())->orderByDesc('created_at')
            ->get(['id', 'title', 'status', 'source_recipe_id', 'review_note', 'created_at', 'published_at']);

        return ['data' => $rows->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'status' => $r->status, 'recipeId' => $r->source_recipe_id,
            'reviewNote' => $r->review_note, 'createdAt' => Clock::iso($r->created_at), 'publishedAt' => Clock::iso($r->published_at)])->all()];
    }

    /* ------------------------------------------------------------------ superadmin */

    public function adminIndex(Request $req)
    {
        $this->requirePlatformAdmin($req);
        $q = $this->parseQuery($req, S::object(['status' => S::enum(['all', 'published', 'pending', 'hidden', 'rejected'])->default('all'), 'q' => S::string()->trim()->max(100)->optional()]));
        $query = DB::table('recipe_templates as t')->leftJoin('companies as c', 'c.id', '=', 't.source_company_id');
        if ($q['status'] !== 'all') {
            $query->where('t.status', $q['status']);
        }
        if (! empty($q['q'])) {
            $query->where('t.title', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $q['q']).'%');
        }
        $rows = $query->orderByRaw("CASE t.status WHEN 'pending' THEN 0 ELSE 1 END")->orderBy('t.course')->orderBy('t.title')
            ->get(['t.id', 't.title', 't.course', 't.segment', 't.status', 't.video_url', 't.created_at', 'c.name as company']);
        $counts = DB::table('recipe_templates')->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status');

        return ['data' => $rows->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'course' => $r->course, 'segment' => $r->segment, 'status' => $r->status,
            'videoUrl' => $r->video_url, 'company' => $r->company, 'createdAt' => Clock::iso($r->created_at)])->all(),
            'counts' => $counts, 'courses' => RecipeTemplates::COURSES, 'segments' => RecipeTemplates::SEGMENTS];
    }

    public function adminShow(Request $req, string $id)
    {
        $this->requirePlatformAdmin($req);
        $t = RecipeTemplates::find($this->uuid($id), false);
        $b = RecipeTemplates::bodyOf($t);

        return ['id' => $t->id, 'title' => $t->title, 'course' => $t->course, 'segment' => $t->segment, 'description' => $t->description, 'portions' => $t->portions,
            'videoUrl' => $t->video_url, 'status' => $t->status, 'items' => $b['items'], 'phases' => $b['phases'], 'proposalNote' => $t->proposal_note, 'reviewNote' => $t->review_note,
            'company' => $t->source_company_id ? DB::table('companies')->where('id', $t->source_company_id)->value('name') : null];
    }

    public function adminUpdate(Request $req, string $id)
    {
        $auth = $this->requirePlatformAdmin($req);
        $t = RecipeTemplates::find($this->uuid($id), false);
        $b = $this->parseBody($req, S::object([
            'title' => S::reqText('Il titolo', 160),
            'course' => S::enum(RecipeTemplates::COURSES),
            'segment' => S::enum(array_keys(RecipeTemplates::SEGMENTS)),
            'description' => S::optText(2000),
            'portions' => S::decOpt(['gt' => 0, 'label' => 'Le porzioni']),
            'videoUrl' => S::optText(500),
            'status' => S::enum(['published', 'pending', 'hidden', 'rejected']),
            'reviewNote' => S::optText(1000),
            'items' => S::array(S::object([
                'name' => S::reqText('Il nome della voce', 160),
                'quantity' => S::decOpt(['gt' => 0, 'label' => 'La quantità']),
                'unit' => S::enum(['g', 'ml', 'pz', 'kg', 'l', 'cl']),
                'category' => S::optText(80),
                'optional' => S::bool()->default(false),
                'keywords' => S::array(S::string()->trim()->max(60))->max(20)->default([]),
            ]))->min(1)->max(100),
        ]));
        $body = RecipeTemplates::bodyOf($t);
        $body['items'] = array_map(fn ($i) => [...$i, 'key' => RecipeTemplates::key($i['name']), 'quantity' => (string) ($i['quantity'] ?? '0')], $b['items']);
        DB::table('recipe_templates')->where('id', $t->id)->update([
            'title' => $b['title'], 'course' => $b['course'], 'segment' => $b['segment'], 'description' => $b['description'] ?? null,
            'portions' => $b['portions'] ?? $t->portions, 'video_url' => self::video($b['videoUrl'] ?? null), 'status' => $b['status'], 'review_note' => $b['reviewNote'] ?? null,
            'published_at' => $b['status'] === 'published' ? ($t->published_at ?? Clock::now()) : $t->published_at,
            'body' => json_encode($body, JSON_UNESCAPED_UNICODE), 'updated_at' => Clock::now(),
        ]);
        Audit::log($t->source_company_id, $auth->userId(), 'recipe_template', $t->id, 'updated', ['status' => $b['status'], 'title' => $b['title']]);

        return ['ok' => true];
    }

    /** Solo link a YouTube, Instagram o TikTok. */
    private static function video(?string $url): ?string
    {
        $url = $url !== null ? trim($url) : null;
        if (! $url) {
            return null;
        }
        if (! preg_match('#^https://#i', $url) || RecipeTemplates::videoKind($url) === null) {
            throw AppError::badRequest('validation_failed', 'Il video deve essere un link https a YouTube, Instagram o TikTok.', ['fields' => ['videoUrl' => 'Link non valido.']]);
        }

        return $url;
    }
}
