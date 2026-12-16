<?php

namespace Plugin\ProviderBridge\Controllers\User;

use App\Http\Controllers\PluginController;
use App\Models\User;
use Illuminate\Http\Request;
use Plugin\ProviderBridge\Services\NodeListService;

class NodeController extends PluginController
{
    public function __construct(private readonly NodeListService $nodes)
    {
    }

    public function index(Request $request)
    {
        // 与原生接口一致，重读当前用户，避免长驻进程复用旧权益。
        $user = User::find($request->user()->id);

        return response(['data' => $user ? $this->nodes->forUser($user) : []])
            ->header('Cache-Control', 'private, no-store')
            ->header('Pragma', 'no-cache');
    }
}
