<?php

namespace App\Domain\PriceIndices\Http\Controllers;

use App\Domain\PriceIndices\Application\Services\ListActiveStatisticalDatasets;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

final class UserStatisticalDatasetsController extends Controller
{
    public function __invoke(ListActiveStatisticalDatasets $datasets): JsonResponse
    {
        return response()->json(['data' => $datasets->execute()]);
    }
}
