<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Content\DraftRefused;
use App\Content\DraftTokens;
use App\Content\DraftWriter;
use App\Content\InvalidEntry;
use App\Content\Reading\FieldValue;
use App\Http\Api\ApiError;
use App\Http\Api\DraftBody;
use App\Http\Controllers\Controller;
use App\Models\Draft;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** What a program writes, and where it is now. Nothing here publishes: that is a person's, in the panel. */
final class DraftsController extends Controller
{
    public function __construct(private readonly DraftWriter $drafts)
    {
    }

    public function put(Request $request, string $id): JsonResponse
    {
        $program = $this->program($request);
        $id = $this->id($id);
        $text = DraftBody::read($request);
        $draft = $this->orRefuse(fn (): Draft => $this->drafts->put($id, $program, $text));

        return $this->answer($draft, $draft->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $program = $this->program($request);

        return $this->answer($this->orRefuse(fn (): Draft => $this->drafts->find($this->id($id), $program)), 200);
    }

    private function program(Request $request): string
    {
        $token = $request->user()->currentAccessToken();

        return $token->can(DraftTokens::ABILITY) ? $token->name : throw ApiError::unauthenticated();
    }

    private function id(string $id): string
    {
        return Str::isUuid($id) ? strtolower($id) : throw ApiError::invalid('The id of a draft is a UUID.');
    }

    /** @param Closure(): Draft $do */
    private function orRefuse(Closure $do): Draft
    {
        try {
            return $do();
        } catch (DraftRefused $refused) {
            throw new ApiError($refused->reason, $refused->reason === DraftRefused::NOT_FOUND ? 404 : 409, $refused->getMessage());
        } catch (InvalidEntry $refused) {
            throw new ApiError('invalid_draft', 422, 'The text breaks the rules of its type.', $refused->violations);
        }
    }

    private function answer(Draft $draft, int $status): JsonResponse
    {
        $version = $draft->load('version')->version;

        return new JsonResponse([
            'id' => $draft->id,
            'state' => $draft->state()->value,
            'type' => $version->type,
            'language' => $version->language,
            'slug' => $version->slug,
            'updated_at' => FieldValue::time($version->updated_at),
        ], $status);
    }
}
