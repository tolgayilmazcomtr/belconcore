<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Ortak sayfalama standardı: ?per_page= (varsayılan 50). Üst sınır uç noktaya göre verilir.
     */
    protected function perPage(Request $request, int $default = 50, int $max = 500): int
    {
        $n = (int) $request->query('per_page', $default);
        return max(1, min($n > 0 ? $n : $default, $max));
    }

    protected function projectId(Request $request): ?int
    {
        $id = $request->header('X-Project-Id') ?? $request->input('active_project_id');
        return $id ? (int) $id : null;
    }
}
