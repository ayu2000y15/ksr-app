<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\Carbon;
use Spatie\Activitylog\Models\Activity;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('activitylog.view');

        $perPage = (int) $request->query('per_page', 25);
        $page = (int) $request->query('page', 1);

        // --- フィルタ条件の取得 ---
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');

        $causers = $request->query('causers', []);
        if (!is_array($causers)) {
            $causers = array_filter(explode(',', (string) $causers), fn ($v) => $v !== '');
        }
        $causerIds = array_values(array_filter(array_map('intval', $causers), fn ($v) => $v > 0));

        $keyword = trim((string) $request->query('keyword', ''));

        // --- クエリ構築 ---
        $query = Activity::with('causer')->orderBy('created_at', 'desc');

        if ($dateFrom) {
            try {
                $query->where('created_at', '>=', Carbon::parse($dateFrom)->startOfDay());
            } catch (\Exception $e) {
                // 無効な日付は無視
            }
        }
        if ($dateTo) {
            try {
                $query->where('created_at', '<=', Carbon::parse($dateTo)->endOfDay());
            } catch (\Exception $e) {
                // 無効な日付は無視
            }
        }

        if (!empty($causerIds)) {
            $query->where('causer_type', User::class)->whereIn('causer_id', $causerIds);
        }

        // キーワード検索: イベント(description/event) / 対象(subject_type, subject_id) / 詳細(properties) を横断
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $query->where(function ($q) use ($like) {
                $q->where('description', 'like', $like)
                    ->orWhere('event', 'like', $like)
                    ->orWhere('subject_type', 'like', $like)
                    ->orWhere('subject_id', 'like', $like)
                    ->orWhere('properties', 'like', $like);
            });
        }

        // --- 操作者プルダウンの選択肢（実際にログを持つユーザーのみ） ---
        $causerOptionIds = Activity::whereNotNull('causer_id')
            ->where('causer_type', User::class)
            ->distinct()
            ->pluck('causer_id');
        $causerOptions = User::whereIn('id', $causerOptionIds)
            ->select('id', 'name')
            ->orderBy('id')
            ->get();

        $filters = [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'causers' => $causerIds,
            'keyword' => $keyword,
        ];

        // JSON（もっとみる / フィルタ適用）リクエスト。InertiaナビゲーションはX-Inertiaヘッダを持つので除外。
        if (($request->wantsJson() || $request->ajax()) && ! $request->header('X-Inertia')) {
            $p = $query->paginate($perPage, ['*'], 'page', $page);
            return response()->json([
                'activities' => $p->items(),
                'meta' => [
                    'current_page' => $p->currentPage(),
                    'last_page' => $p->lastPage(),
                    'per_page' => $p->perPage(),
                    'total' => $p->total(),
                ],
            ]);
        }

        // 初期表示はInertiaでフルページ描画
        $activities = $query->paginate($perPage)->withQueryString();
        return inertia('admin/activity-logs/index', [
            'activities' => $activities,
            'filters' => $filters,
            'causerOptions' => $causerOptions,
        ]);
    }
}
