<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\Game\CollectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Album de la Collection : cartes, progression et prochaine carte (CollectionService::album). */
class CollectionController extends Controller
{
    use ApiResponse;

    public function index(Request $request, CollectionService $collection): JsonResponse
    {
        return $this->success('Collection.', $collection->album($request->user()));
    }

    public function personalities(Request $request, CollectionService $collection): JsonResponse
    {
        return $this->success('Collection.', $collection->album($request->user(), 'personality'));
    }

    public function monuments(Request $request, CollectionService $collection): JsonResponse
    {
        return $this->success('Collection.', $collection->album($request->user(), 'monument'));
    }

    public function traditions(Request $request, CollectionService $collection): JsonResponse
    {
        return $this->success('Collection.', $collection->album($request->user(), 'tradition'));
    }
}
