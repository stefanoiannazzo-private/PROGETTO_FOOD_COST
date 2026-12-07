<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\DishPhotos;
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
            'courses' => (function () {
                $have = DB::table('recipe_templates')->where('status', 'published')->distinct()->pluck('course')->all();

                return array_values(array_merge(array_intersect(RecipeTemplates::COURSES, $have), array_diff($have, RecipeTemplates::COURSES)));
            })(),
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
            ->get(['t.id', 't.title', 't.course', 't.segment', 't.status', 't.video_url', 't.created_at', 't.photo_at', 'c.name as company']);
        $counts = DB::table('recipe_templates')->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status');

        return ['data' => $rows->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'course' => $r->course, 'segment' => $r->segment, 'status' => $r->status,
            'videoUrl' => $r->video_url, 'company' => $r->company, 'createdAt' => Clock::iso($r->created_at), 'photoAt' => Clock::iso($r->photo_at)])->all(),
            'counts' => $counts, 'courses' => RecipeTemplates::COURSES, 'segments' => RecipeTemplates::SEGMENTS,
            'aiPhotos' => DishPhotos::aiEnabled(),
            'missingPhotos' => DB::table('recipe_templates')->where('status', 'published')->whereNull('photo_path')->pluck('id')->all()];
    }

    public function adminShow(Request $req, string $id)
    {
        $this->requirePlatformAdmin($req);
        $t = RecipeTemplates::find($this->uuid($id), false);
        $b = RecipeTemplates::bodyOf($t);

        return ['id' => $t->id, 'title' => $t->title, 'course' => $t->course, 'segment' => $t->segment, 'description' => $t->description, 'portions' => $t->portions,
            'videoUrl' => $t->video_url, 'status' => $t->status, 'items' => $b['items'], 'phases' => $b['phases'], 'proposalNote' => $t->proposal_note, 'reviewNote' => $t->review_note,
            'photoAt' => Clock::iso($t->photo_at), 'photoSource' => $t->photo_source, 'candidate' => $t->photo_candidate_path !== null, 'aiPhotos' => DishPhotos::aiEnabled(),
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

    /* ------------------------------------------------------------------ foto (D51) */

    /** Foto del modello: per tutti gli utenti se pubblicato; la foto generata in attesa solo per il superadmin. */
    public function photo(Request $req, string $id)
    {
        $auth = $this->requireAuth($req);
        $admin = $auth->isPlatformAdmin();
        $t = RecipeTemplates::find($this->uuid($id), ! $admin);

        return DishPhotos::response($admin && $req->query('candidate') ? $t->photo_candidate_path : $t->photo_path);
    }

    public function adminPhotoUpload(Request $req, string $id)
    {
        $auth = $this->requirePlatformAdmin($req);
        $t = RecipeTemplates::find($this->uuid($id), false);
        if (! $req->boolean('rights')) {
            throw AppError::badRequest('validation_failed', 'Conferma di avere i diritti per pubblicare questa foto.', ['fields' => ['rights' => 'Obbligatorio.']]);
        }
        $rel = DishPhotos::store(DishPhotos::fromUpload($req->file('file')), 'tpl');

        return $this->setTemplatePhoto($t, $rel, 'upload', $auth->userId());
    }

    /** Genera una foto con l'AI: resta «in attesa» finché non la usi (con auto=1 la usa subito, per le foto mancanti). */
    public function adminPhotoGenerate(Request $req, string $id)
    {
        $auth = $this->requirePlatformAdmin($req);
        $t = RecipeTemplates::find($this->uuid($id), false);
        $b = RecipeTemplates::bodyOf($t);
        $jpeg = DishPhotos::generate(DishPhotos::prompt($t->title, $t->description, array_column($b['items'], 'name'), $t->course));
        $rel = DishPhotos::store($jpeg, 'tpl-ai');
        if ($req->boolean('auto')) {
            return $this->setTemplatePhoto($t, $rel, 'ai', $auth->userId());
        }
        DishPhotos::delete($t->photo_candidate_path);
        DB::table('recipe_templates')->where('id', $t->id)->update(['photo_candidate_path' => $rel, 'updated_at' => Clock::now()]);

        return ['candidate' => true];
    }

    public function adminPhotoAccept(Request $req, string $id)
    {
        $auth = $this->requirePlatformAdmin($req);
        $t = RecipeTemplates::find($this->uuid($id), false);
        if (! $t->photo_candidate_path) {
            throw AppError::notFound('Foto generata');
        }
        DB::table('recipe_templates')->where('id', $t->id)->update(['photo_candidate_path' => null]);

        return $this->setTemplatePhoto($t, $t->photo_candidate_path, 'ai', $auth->userId());
    }

    public function adminPhotoDelete(Request $req, string $id)
    {
        $auth = $this->requirePlatformAdmin($req);
        $t = RecipeTemplates::find($this->uuid($id), false);
        if ($req->query('candidate')) {
            DishPhotos::delete($t->photo_candidate_path);
            DB::table('recipe_templates')->where('id', $t->id)->update(['photo_candidate_path' => null]);

            return ['ok' => true];
        }
        DishPhotos::delete($t->photo_path);
        DB::table('recipe_templates')->where('id', $t->id)->update(['photo_path' => null, 'photo_source' => null, 'photo_at' => null, 'updated_at' => Clock::now()]);
        Audit::log($t->source_company_id, $auth->userId(), 'recipe_template', $t->id, 'photo_removed');

        return ['ok' => true];
    }

    private function setTemplatePhoto(object $t, string $rel, string $source, string $userId): array
    {
        $old = DB::table('recipe_templates')->where('id', $t->id)->value('photo_path');
        DB::table('recipe_templates')->where('id', $t->id)->update(['photo_path' => $rel, 'photo_source' => $source, 'photo_at' => Clock::now(), 'updated_at' => Clock::now()]);
        if ($old && $old !== $rel) {
            DishPhotos::delete($old);
        }
        Audit::log($t->source_company_id, $userId, 'recipe_template', $t->id, 'photo_set', ['source' => $source]);

        return ['ok' => true, 'photoAt' => Clock::iso(Clock::now())];
    }

    /* foto facoltativa della ricetta del locale */

    public function recipePhoto(Request $req, string $id)
    {
        $ctx = $this->requireCompany($req, 'recipes.read');
        $r = DB::table('recipes')->where('id', $this->uuid($id))->where('company_id', $ctx->companyId())->first(['photo_path']) ?? throw AppError::notFound('Ricetta');

        return DishPhotos::response($r->photo_path);
    }

    public function recipePhotoUpload(Request $req, string $id)
    {
        $ctx = $this->requireCompany($req, 'recipes.manage');
        $id = $this->uuid($id);
        $r = DB::table('recipes')->where('id', $id)->where('company_id', $ctx->companyId())->first(['id', 'photo_path']) ?? throw AppError::notFound('Ricetta');
        $rel = DishPhotos::store(DishPhotos::fromUpload($req->file('file')), 'rec');
        DB::table('recipes')->where('id', $id)->update(['photo_path' => $rel, 'photo_at' => Clock::now()]);
        DishPhotos::delete($r->photo_path);
        Audit::log($ctx->companyId(), $ctx->userId(), 'recipe', $id, 'photo_set');

        return ['ok' => true, 'photoAt' => Clock::iso(Clock::now())];
    }

    public function recipePhotoDelete(Request $req, string $id)
    {
        $ctx = $this->requireCompany($req, 'recipes.manage');
        $id = $this->uuid($id);
        $r = DB::table('recipes')->where('id', $id)->where('company_id', $ctx->companyId())->first(['id', 'photo_path']) ?? throw AppError::notFound('Ricetta');
        DishPhotos::delete($r->photo_path);
        DB::table('recipes')->where('id', $id)->update(['photo_path' => null, 'photo_at' => null]);
        Audit::log($ctx->companyId(), $ctx->userId(), 'recipe', $id, 'photo_removed');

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
