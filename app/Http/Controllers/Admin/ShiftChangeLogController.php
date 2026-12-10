<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ShiftChangeLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ShiftChangeLogController extends Controller
{
    /**
     * 閲覧・編集の権限チェック（システム管理者 または シフト編集権限者）。
     */
    private function authorizeAccess(): void
    {
        $user = Auth::user();
        if ($user && $user->hasRole('システム管理者')) {
            return;
        }
        // シフト管理（閲覧）権限があれば閲覧・メモ編集を許可
        if ($user && $user->hasPermissionTo('shift.view')) {
            return;
        }
        abort(403, 'この操作を行う権限がありません。');
    }

    public function index(Request $request)
    {
        $this->authorizeAccess();

        $perPage = (int) $request->query('per_page', 50);
        $page = (int) $request->query('page', 1);

        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');

        $parseIds = function ($raw): array {
            if (!is_array($raw)) {
                $raw = array_filter(explode(',', (string) $raw), fn ($v) => $v !== '');
            }
            return array_values(array_filter(array_map('intval', $raw), fn ($v) => $v > 0));
        };
        $userIds = $parseIds($request->query('users', []));
        $causerIds = $parseIds($request->query('causers', []));

        $query = ShiftChangeLog::with(['causer:id,name', 'user:id,name', 'memoUpdatedBy:id,name'])
            ->orderBy('created_at', 'desc');

        if ($dateFrom) {
            try {
                $query->where('created_at', '>=', Carbon::parse($dateFrom)->startOfDay());
            } catch (\Exception $e) {
                // ignore
            }
        }
        if ($dateTo) {
            try {
                $query->where('created_at', '<=', Carbon::parse($dateTo)->endOfDay());
            } catch (\Exception $e) {
                // ignore
            }
        }
        if (!empty($userIds)) {
            $query->whereIn('user_id', $userIds);
        }
        if (!empty($causerIds)) {
            $query->whereIn('causer_id', $causerIds);
        }

        // プルダウン選択肢（実際に履歴に登場するユーザーのみ）
        $affectedUserIds = ShiftChangeLog::distinct()->pluck('user_id');
        $userOptions = User::whereIn('id', $affectedUserIds)->select('id', 'name')->orderBy('id')->get();

        $causerOptionIds = ShiftChangeLog::whereNotNull('causer_id')->distinct()->pluck('causer_id');
        $causerOptions = User::whereIn('id', $causerOptionIds)->select('id', 'name')->orderBy('id')->get();

        $filters = [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'users' => $userIds,
            'causers' => $causerIds,
        ];

        if (($request->wantsJson() || $request->ajax()) && ! $request->header('X-Inertia')) {
            $p = $query->paginate($perPage, ['*'], 'page', $page);
            return response()->json([
                'logs' => $p->items(),
                'meta' => [
                    'current_page' => $p->currentPage(),
                    'last_page' => $p->lastPage(),
                    'per_page' => $p->perPage(),
                    'total' => $p->total(),
                ],
            ]);
        }

        $logs = $query->paginate($perPage)->withQueryString();
        return inertia('admin/shift-change-logs/index', [
            'logs' => $logs,
            'filters' => $filters,
            'userOptions' => $userOptions,
            'causerOptions' => $causerOptions,
        ]);
    }

    /**
     * 履歴にメモを追記/更新する。
     */
    public function updateMemo(Request $request, ShiftChangeLog $shiftChangeLog)
    {
        $this->authorizeAccess();

        $data = $request->validate([
            'memo' => 'nullable|string|max:2000',
        ]);

        $shiftChangeLog->update([
            'memo' => $data['memo'] !== null && trim($data['memo']) !== '' ? $data['memo'] : null,
            'memo_updated_by' => Auth::id(),
            'memo_updated_at' => now(),
        ]);

        $shiftChangeLog->load('memoUpdatedBy:id,name');

        return response()->json([
            'message' => 'メモを保存しました。',
            'log' => [
                'id' => $shiftChangeLog->id,
                'memo' => $shiftChangeLog->memo,
                'memo_updated_at' => $shiftChangeLog->memo_updated_at,
                'memo_updated_by' => $shiftChangeLog->memoUpdatedBy ? ['id' => $shiftChangeLog->memoUpdatedBy->id, 'name' => $shiftChangeLog->memoUpdatedBy->name] : null,
            ],
        ]);
    }
}
