<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\UpdateService;
use Illuminate\Http\Request;

class UpdateController extends Controller
{
    protected $updateService;

    public function __construct(UpdateService $updateService)
    {
        $this->updateService = $updateService;
    }

    public function checkUpdate(Request $request)
    {
        $force = $request->boolean('force', false);
        return $this->success($this->updateService->checkForUpdates($force));
    }

    public function executeUpdate()
    {
        $result = $this->updateService->executeUpdate(false);
        if (!empty($result['success'])) {
            return $this->success($result);
        }
        return response()->json([
            'status' => 'fail',
            'message' => $result['message'] ?? '更新失败',
            'data' => $result,
        ], 400);
    }
}