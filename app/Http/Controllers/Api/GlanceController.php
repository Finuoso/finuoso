<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\GlanceSnapshot;
use Illuminate\Http\JsonResponse;

/**
 * The phone's glance: net worth, the budget year so far, and the open savings
 * goals — a fixed set, not the user's dashboard layout. The field list lives in
 * App\Support\GlanceSnapshot, shared with the MCP server's `financial_snapshot`
 * tool; its docblock says why it restates the widgets rather than passing them on.
 */
class GlanceController extends Controller
{
    public function __invoke(GlanceSnapshot $snapshot): JsonResponse
    {
        return response()->json(['data' => $snapshot->data()]);
    }
}
