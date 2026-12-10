<?php

namespace App\Http\Controllers;

use App\Models\Shift;
use App\Models\Holiday;
use App\Models\User;
use App\Models\DefaultShift;
use App\Models\ShiftDetail;
use App\Models\ShiftChangeLog;
use App\Models\Season;
use Carbon\Carbon;
use Inertia\Inertia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use App\Models\ShiftApplication;

class ShiftController extends Controller
{
    public function index(Request $request)
    {
        // シフト管理画面の権限チェック
        if (Auth::user()->hasRole('システム管理者')) {
            // システム管理者は全て表示可
        } else {
            // shift.viewAny 権限が必要
            $this->authorize('viewAny', Shift::class);
        }

        // determine the month to display (from query param or current month)
        $month = $request->get('month') ? Carbon::parse($request->get('month')) : Carbon::now();

        // load shifts for 4 payroll periods: previous month's 16th to current+3 month's 15th
        // (mirrors the frontend visibleDays range in month-editor.tsx)
        $startDate = $month->copy()->subMonthNoOverflow()->startOfMonth()->addDays(15); // previous month 16th
        $endDate = $month->copy()->addMonths(3)->startOfMonth()->addDays(14); // current+3 month 15th

        $shifts = Shift::query()
            ->whereBetween('date', [$startDate, $endDate])
            ->get();

        // only include active users in the month editor (prefer position ordering then id)
        $viewingSeason = Season::viewing();
        $usersQuery = User::select(
            'id',
            'name',
            'position',
            'season_no',
            'preferred_week_days',
            'preferred_week_days_count',
            'has_car',
            'employment_start_date',
            'employment_end_date',
            'employment_condition',
            'default_start_time',
            'default_end_time',
            'employment_notes',
            'memo',
        )
            ->with(['roles' => function ($q) {
                $q->select('roles.id', 'roles.name')->orderBy('roles.id');
            }])
            ->where('status', 'active')->orderByRaw('season_no IS NULL')->orderBy('season_no')->orderBy('position')->orderBy('id');
        if ($viewingSeason) {
            $usersQuery->where('season_id', $viewingSeason->id);
        }
        $users = $usersQuery->get();
        $holidays = Holiday::whereBetween('date', [$startDate, $endDate])
            ->pluck('date')
            ->map(function ($d) {
                return Carbon::parse($d)->toDateString();
            })
            ->toArray();

        // build existing shifts map: user_id => [ 'YYYY-MM-DD' => shift_type ]
        $existingShifts = [];
        $publishedDates = [];
        foreach ($shifts as $s) {
            $uid = $s->user_id;
            $date = Carbon::parse($s->date)->toDateString();
            if (!isset($existingShifts[$uid])) $existingShifts[$uid] = [];
            $existingShifts[$uid][$date] = $s->shift_type;
            // Track published dates
            if ($s->is_published) {
                $publishedDates[$date] = true;
            }
        }

        // load shift_details for 4 months with user relation
        $shiftDetails = ShiftDetail::with('user')
            ->whereBetween('date', [$startDate, $endDate])
            ->get()
            ->map(function ($sd) {
                $arr = $sd->toArray();
                $attrs = $sd->getAttributes();
                // override raw values
                $arr['start_time'] = $attrs['start_time'] ?? null;
                $arr['end_time'] = $attrs['end_time'] ?? null;
                $arr['date'] = $attrs['date'] ?? ($arr['date'] ?? null);
                // attach shift_type and step_out from shifts table for the same user/date
                try {
                    $rawDate = $attrs['date'] ?? ($arr['date'] ?? null);
                    $shiftDate = $rawDate ? Carbon::parse($rawDate)->toDateString() : null;
                    if ($shiftDate && isset($attrs['user_id'])) {
                        $shiftRec = Shift::where('user_id', $attrs['user_id'])->whereRaw('date(date) = ?', [$shiftDate])->first();
                        $arr['shift_type'] = $shiftRec ? $shiftRec->shift_type : null;
                        $arr['step_out'] = $shiftRec ? ($shiftRec->step_out ?? 0) : 0;
                        $arr['position'] = $shiftRec ? ($shiftRec->position ?? null) : null;
                    } else {
                        $arr['shift_type'] = null;
                        $arr['step_out'] = 0;
                        $arr['position'] = null;
                    }
                } catch (\Exception $e) {
                    $arr['shift_type'] = null;
                    $arr['step_out'] = 0;
                }
                return $arr;
            });

        return inertia('shifts/index', [
            'shifts' => $shifts,
            'users' => $users,
            'holidays' => $holidays,
            'existingShifts' => $existingShifts,
            'publishedDates' => array_keys($publishedDates),
            'shiftDetails' => $shiftDetails,
            // upcoming shift applications (future dates only, include user relation)
            'upcomingApplications' => ShiftApplication::with('user')->where('date', '>', Carbon::now()->startOfDay())->orderBy('date', 'asc')->get(),
            // include default shift patterns so frontend can determine which shift types are available per weekday/holiday
            'defaultShifts' => DefaultShift::all(),
            'queryParams' => $request->query() ?: null,
        ]);
    }

    /**
     * 指定月の日別「昼/夜」出勤人数を返す（昨年参考カレンダー用）。
     * Accepts ?month=YYYY-MM(-DD) and returns per-date day/night counts + holidays.
     * シーズンに関わらず、その月に存在する全シフトを集計する（過去実績の参考値）。
     */
    public function attendanceCounts(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // システム管理者は全て閲覧可
        } else {
            $this->authorize('viewAny', Shift::class);
        }

        // 期間は from/to（日付範囲）優先。無ければ month（その月の月初〜月末）。
        if ($request->filled('from') && $request->filled('to')) {
            $rangeStart = Carbon::parse($request->get('from'))->toDateString();
            $rangeEnd = Carbon::parse($request->get('to'))->toDateString();
        } else {
            $month = $request->get('month') ? Carbon::parse($request->get('month')) : Carbon::now();
            $rangeStart = $month->copy()->startOfMonth()->toDateString();
            $rangeEnd = $month->copy()->endOfMonth()->toDateString();
        }

        $rows = Shift::query()
            ->whereBetween('date', [$rangeStart, $rangeEnd])
            ->whereIn('shift_type', ['day', 'night'])
            ->selectRaw('DATE(date) as d, shift_type, COUNT(*) as cnt')
            ->groupBy('d', 'shift_type')
            ->get();

        $counts = [];
        foreach ($rows as $r) {
            $d = Carbon::parse($r->d)->toDateString();
            if (!isset($counts[$d])) {
                $counts[$d] = ['day' => 0, 'night' => 0];
            }
            $counts[$d][$r->shift_type] = (int) $r->cnt;
        }

        $holidays = Holiday::whereBetween('date', [$rangeStart, $rangeEnd])
            ->get(['date', 'name'])
            ->map(fn ($h) => ['date' => Carbon::parse($h->date)->toDateString(), 'name' => $h->name])
            ->values();

        return response()->json([
            'from' => $rangeStart,
            'to' => $rangeEnd,
            'counts' => $counts,
            'holidays' => $holidays,
        ]);
    }

    /**
     * Return a dedicated daily timeline page for a single date.
     * Accepts ?date=YYYY-MM-DD and returns shiftDetails filtered to that date.
     */
    public function daily(Request $request)
    {
        // 日間タイムライン画面の権限チェック
        if (Auth::user()->hasRole('システム管理者')) {
            // システム管理者は全て表示可
        } elseif (!Auth::user()->hasPermissionTo('shift.daily.view')) {
            abort(403, '日間タイムラインを表示する権限がありません。');
        }

        $date = $request->get('date');
        if (!$date) {
            // If no date provided, redirect back to index
            return Redirect::route('shifts.index');
        }

        // ensure date string is canonical
        try {
            $d = Carbon::parse($date)->toDateString();
        } catch (\Exception $e) {
            return Redirect::route('shifts.index');
        }

        // fetch shift details that belong to the requested date.
        // We include rows where the `date` column equals the day, and also
        // any shift_details whose start_time or end_time fall within the day
        // (this captures cross-midnight shifts that span the day).
        $startOfDay = Carbon::parse($d)->startOfDay()->toDateTimeString();
        $endOfDay = Carbon::parse($d)->endOfDay()->toDateTimeString();

        $shiftDetails = ShiftDetail::with('user')
            ->where(function ($q) use ($d, $startOfDay, $endOfDay) {
                // match if the date column equals the day
                $q->whereRaw('date(date) = ?', [$d])
                    // OR if the shift interval overlaps the day window
                    ->orWhere(function ($qq) use ($startOfDay, $endOfDay) {
                        $qq->where('start_time', '<=', $endOfDay)
                            ->where('end_time', '>=', $startOfDay);
                    });
            })
            ->get();

        // Ensure we pass the raw DB-stored datetime strings (not Carbon instances)
        $shiftDetails = $shiftDetails->map(function ($sd) {
            $arr = $sd->toArray();
            $attrs = $sd->getAttributes();
            // override start_time/end_time/date with raw DB values if present
            $arr['start_time'] = $attrs['start_time'] ?? null;
            $arr['end_time'] = $attrs['end_time'] ?? null;
            $arr['date'] = $attrs['date'] ?? ($arr['date'] ?? null);
            // attach shift_type, step_out, meal_ticket, and position from shifts table for the same user/date
            try {
                $rawDate = $attrs['date'] ?? ($arr['date'] ?? null);
                $shiftDate = $rawDate ? Carbon::parse($rawDate)->toDateString() : null;
                if ($shiftDate && isset($attrs['user_id'])) {
                    $shiftRec = Shift::where('user_id', $attrs['user_id'])->whereRaw('date(date) = ?', [$shiftDate])->first();
                    $arr['shift_type'] = $shiftRec ? $shiftRec->shift_type : null;
                    $arr['step_out'] = $shiftRec ? ($shiftRec->step_out ?? 0) : 0;
                    $arr['meal_ticket'] = $shiftRec ? ($shiftRec->meal_ticket ?? 1) : 1;
                    $arr['position'] = $shiftRec ? ($shiftRec->position ?? null) : null;
                } else {
                    $arr['shift_type'] = null;
                    $arr['step_out'] = 0;
                    $arr['meal_ticket'] = 1;
                    $arr['position'] = null;
                }
            } catch (\Exception $e) {
                $arr['shift_type'] = null;
                $arr['step_out'] = 0;
                $arr['meal_ticket'] = 1;
            }
            return $arr;
        });

        // (debug removed)

        // 10分休憩のデータも取得
        $shortBreaks = \App\Models\ShortBreak::where('date', $d)->get()->keyBy('user_id');

        $viewingSeason = Season::viewing();
        $dailyUsersQuery = User::select('id', 'name', 'status', 'position', 'season_no')->where('status', 'active')->orderByRaw('season_no IS NULL')->orderBy('season_no')->orderBy('position')->orderBy('id');
        if ($viewingSeason) {
            $dailyUsersQuery->where('season_id', $viewingSeason->id);
        }

        return Inertia::render('shifts/daily', [
            'date' => $d,
            'shiftDetails' => $shiftDetails,
            // include active users so the daily page can show a user picker for quick-add
            'users' => $dailyUsersQuery->get(),
            'shortBreaks' => $shortBreaks,
            'queryParams' => $request->query() ?: null,
        ]);
    }

    /**
     * Bulk update/create shifts for a month (entries: [{user_id, date, shift_type}])
     */
    public function bulkUpdate(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } else {
            // Allow users with shift.create or shift.view permission
            if (!Auth::user()->hasPermissionTo('shift.create') && !Auth::user()->hasPermissionTo('shift.daily.view')) {
                abort(403, 'この操作を行う権限がありません。');
            }
        }

        $data = $request->validate([
            'entries' => 'required|array|min:1',
            'entries.*.user_id' => 'required|exists:users,id',
            'entries.*.date' => 'required|date',
            // allow null to indicate deletion of existing shift
            'entries.*.shift_type' => 'nullable|in:day,night,leave',
        ]);

        // Check if any date in the entries is already published
        $datePublishStatus = [];
        foreach ($data['entries'] as $entry) {
            $dateStr = Carbon::parse($entry['date'])->toDateString();
            if (!isset($datePublishStatus[$dateStr])) {
                // Check if this date has any published shifts
                $hasPublished = Shift::whereRaw('date(date) = ?', [$dateStr])
                    ->where('is_published', true)
                    ->exists();
                $datePublishStatus[$dateStr] = $hasPublished;
            }
        }

        foreach ($data['entries'] as $entry) {
            // Check if this date falls on a user's preferred holiday weekday
            $user = User::find($entry['user_id']);
            if (!$user) {
                continue;
            }

            $dateObj = Carbon::parse($entry['date']);
            $weekday = (int) $dateObj->dayOfWeek;

            // 変更前の状態を記録（履歴用）
            $fromState = $this->currentShiftState($entry['user_id'], $entry['date']);

            // Parse preferred weekly holidays (same logic as autoRegisterEmploymentPeriod)
            $prefsRaw = $user->preferred_week_days ?? [];
            if (!is_array($prefsRaw) && is_string($prefsRaw)) {
                $decoded = json_decode($prefsRaw, true);
                $prefs = is_array($decoded) ? $decoded : [$prefsRaw];
            } elseif (is_array($prefsRaw)) {
                $prefs = $prefsRaw;
            } else {
                $prefs = (array) $prefsRaw;
            }

            // Normalize preferred weekdays to integers (0-6)
            $preferredHolidayWeekdays = [];
            foreach ($prefs as $wk) {
                $wkInt = null;
                if (is_numeric($wk)) {
                    $wkInt = (int) $wk;
                } else {
                    $s = strtolower(trim((string) $wk));
                    $map = [
                        'sun' => 0,
                        'sunday' => 0,
                        '日' => 0,
                        'mon' => 1,
                        'monday' => 1,
                        '月' => 1,
                        'tue' => 2,
                        'tues' => 2,
                        'tuesday' => 2,
                        '火' => 2,
                        'wed' => 3,
                        'wednesday' => 3,
                        '水' => 3,
                        'thu' => 4,
                        'thurs' => 4,
                        'thursday' => 4,
                        '木' => 4,
                        'fri' => 5,
                        'friday' => 5,
                        '金' => 5,
                        'sat' => 6,
                        'saturday' => 6,
                        '土' => 6,
                    ];
                    if (isset($map[$s])) $wkInt = $map[$s];
                }
                if ($wkInt !== null) {
                    $preferredHolidayWeekdays[] = $wkInt;
                }
            }

            // 固定休の日でも、手動で出勤（day/night）を設定した場合は許可する
            // shift_typeがnullまたはleaveの場合のみ、固定休チェックを適用
            if (in_array($weekday, $preferredHolidayWeekdays, true) && ($entry['shift_type'] === null || $entry['shift_type'] === 'leave')) {
                // Remove existing shift and details for this date
                $existingShift = Shift::where('user_id', $entry['user_id'])->whereRaw('date(date) = ?', [$entry['date']])->first();
                if ($existingShift) {
                    ShiftDetail::where('user_id', $entry['user_id'])->whereRaw('date(date) = ?', [$entry['date']])->delete();
                    $existingShift->delete();
                }
                $this->logShiftChange($entry['user_id'], $entry['date'], $fromState, 'none', 'manual');
                continue;
            }

            // upsert by user_id + date
            $shift = Shift::where('user_id', $entry['user_id'])->whereRaw('date(date) = ?', [$entry['date']])->first();
            if ($shift) {
                // If client cleared the value or set to leave, remove scheduled shift_details for that date
                if (is_null($entry['shift_type']) || $entry['shift_type'] === '') {
                    // remove all shift details for that user/date (work, break, etc.) when clearing the shift
                    ShiftDetail::where('user_id', $entry['user_id'])->whereRaw('date(date) = ?', [$entry['date']])->delete();
                    $shift->delete();
                } elseif ($entry['shift_type'] === 'leave') {
                    // update to leave and remove any existing details for that date (including breaks)
                    ShiftDetail::where('user_id', $entry['user_id'])->whereRaw('date(date) = ?', [$entry['date']])->delete();
                    $shift->update(['shift_type' => $entry['shift_type']]);
                } else {
                    // day or night: update and ensure shift_details exist
                    $shift->update(['shift_type' => $entry['shift_type']]);
                    $this->applyDefaultShiftDetails($entry['user_id'], $entry['date'], $entry['shift_type']);
                }
            } else {
                if (!is_null($entry['shift_type']) && $entry['shift_type'] !== '') {
                    // Check if this date is already published, and auto-publish new shifts
                    $dateStr = Carbon::parse($entry['date'])->toDateString();
                    $isPublished = $datePublishStatus[$dateStr] ?? false;

                    $new = Shift::create([
                        'user_id' => $entry['user_id'],
                        'date' => $entry['date'],
                        'shift_type' => $entry['shift_type'],
                        'is_published' => $isPublished, // Auto-publish if date is already published
                    ]);
                    // If leave was set, ensure there are no scheduled shift_details; otherwise create from defaults
                    if ($entry['shift_type'] === 'leave') {
                        // ensure no shift_details remain for this date when marking as leave
                        ShiftDetail::where('user_id', $entry['user_id'])->whereRaw('date(date) = ?', [$entry['date']])->delete();
                    } else {
                        $this->applyDefaultShiftDetails($entry['user_id'], $entry['date'], $entry['shift_type']);
                    }
                }
            }

            // Also update existing shifts to published if the date is published
            if ($shift && !$shift->is_published) {
                $dateStr = Carbon::parse($entry['date'])->toDateString();
                if ($datePublishStatus[$dateStr] ?? false) {
                    $shift->update(['is_published' => true]);
                }
            }

            // 変更後の状態を記録（履歴用）
            $toState = $this->currentShiftState($entry['user_id'], $entry['date']);
            $this->logShiftChange($entry['user_id'], $entry['date'], $fromState, $toState, 'manual');
        }

        // If request expects JSON (axios/ajax), return a JSON response so frontend can handle it.
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => 'シフトを更新しました。'], 200);
        }

        return Redirect::route('shifts.index')->with('success', 'シフトを更新しました。');
    }

    /**
     * Mark a single user's date as break/leave immediately.
     * Creates or updates Shift to 'leave' and adds a ShiftDetail of type 'break' with empty times.
     */
    public function markBreak(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } elseif (Auth::user()->hasPermissionTo('shift_application.create')) {
            // allow when user has the shift_application.create permission (align with frontend)
        } else {
            $this->authorize('create', Shift::class);
        }

        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'date' => 'required|date',
        ]);

        $fromState = $this->currentShiftState($data['user_id'], $data['date']);

        $shift = Shift::where('user_id', $data['user_id'])->whereRaw('date(date) = ?', [$data['date']])->first();
        if ($shift) {
            $shift->update(['shift_type' => 'leave']);
        } else {
            $shift = Shift::create(['user_id' => $data['user_id'], 'date' => $data['date'], 'shift_type' => 'leave']);
        }

        // For a leave day, remove any shift_details for that user/date (work, break, scheduled, actual)
        ShiftDetail::where('user_id', $data['user_id'])->whereRaw('date(date) = ?', [$data['date']])->delete();

        $this->logShiftChange($data['user_id'], $data['date'], $fromState, 'leave', 'mark_break');

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => '休に変更しました。'], 200);
        }

        return Redirect::back()->with('success', '休に変更しました。');
    }

    /**
     * Mark a single user's date as step-out (中抜け) immediately.
     * Creates or updates Shift to set step_out = 1. Does not change shift_type.
     */
    public function markStepOut(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } elseif (Auth::user()->hasPermissionTo('shift_application.create')) {
            // allow with shift_application.create permission
        } else {
            $this->authorize('create', Shift::class);
        }

        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'date' => 'required|date',
        ]);

        $shift = Shift::where('user_id', $data['user_id'])->whereRaw('date(date) = ?', [$data['date']])->first();
        if ($shift) {
            $shift->update(['step_out' => 1]);
        } else {
            // create a shift record with default shift_type as 'day' if unknown, but keep step_out = 1
            $shift = Shift::create(['user_id' => $data['user_id'], 'date' => $data['date'], 'shift_type' => 'day', 'step_out' => 1]);
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => '中抜けに変更しました。'], 200);
        }

        return Redirect::back()->with('success', '中抜けに変更しました。');
    }

    /**
     * Set a per-shift position marker (e.g. 'snowboard'|'ski'|'leader') for a user/date.
     * Supports multiple positions as comma-separated string (e.g. 'leader,gatekeeper').
     * Leader requires 'assign_leader' permission, other positions require 'shift.daily.manage'.
     * Expects POST: user_id, date, position (string|null). Returns JSON on AJAX.
     */
    public function markPosition(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'date' => 'required|date',
            'position' => 'nullable|string',
        ]);

        // カンマ区切りのポジションを配列に分割してバリデーション
        $allowedPositions = ['leader', 'gatekeeper', 'register', 'boots', 'snowboard', 'ski', 'free'];
        if (!empty($data['position'])) {
            $positions = array_map('trim', explode(',', $data['position']));
            foreach ($positions as $pos) {
                if (!in_array($pos, $allowedPositions)) {
                    return response()->json(['message' => '無効なポジションが含まれています: ' . $pos], 422);
                }
            }

            $hasLeader = in_array('leader', $positions);
            $hasOtherPositions = count(array_diff($positions, ['leader'])) > 0;

            // リーダー権限のチェック
            if ($hasLeader && !Auth::user()->hasRole('システム管理者')) {
                if (!Auth::user()->hasPermissionTo('assign_leader')) {
                    return response()->json(['message' => 'リーダーを付与する権限がありません。'], 403);
                }
            }

            // その他のポジション（門番、レジなど）の権限チェック
            if ($hasOtherPositions && !Auth::user()->hasRole('システム管理者')) {
                if (!Auth::user()->hasPermissionTo('shift.daily.manage')) {
                    return response()->json(['message' => 'ポジションを設定する権限がありません。'], 403);
                }
            }
        }

        $shift = Shift::where('user_id', $data['user_id'])->whereRaw('date(date) = ?', [$data['date']])->first();
        if ($shift) {
            $shift->update(['position' => $data['position']]);
        } else {
            // create a default day shift if needed and set position
            $shift = Shift::create(['user_id' => $data['user_id'], 'date' => $data['date'], 'shift_type' => 'day', 'position' => $data['position']]);
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => 'ポジションを更新しました。', 'position' => $shift->position], 200);
        }

        return Redirect::back()->with('success', 'ポジションを更新しました。');
    }

    /**
     * Mark a single user's date as meal_ticket = 0 (食券不要)
     */
    public function markMealTicket(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } elseif (Auth::user()->hasPermissionTo('shift_application.create')) {
            // allow with shift_application.create permission
        } else {
            $this->authorize('update', Shift::class);
        }

        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'date' => 'required|date',
        ]);

        $shift = Shift::where('user_id', $data['user_id'])->whereRaw('date(date) = ?', [$data['date']])->first();
        if ($shift) {
            $shift->update(['meal_ticket' => 0]);
        } else {
            // create a default day shift and set meal_ticket=0
            $shift = Shift::create(['user_id' => $data['user_id'], 'date' => $data['date'], 'shift_type' => 'day', 'meal_ticket' => 0]);
        }

        // create a ShiftApplication record to record this change
        try {
            ShiftApplication::create([
                'user_id' => $data['user_id'],
                'date' => $data['date'],
                'type' => 'meal_ticket',
                'status' => 'approved',
                'reason' => '食券不要',
            ]);
        } catch (\Exception $e) {
            // ignore failures in application recording
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => '食券不要に設定しました。'], 200);
        }

        return Redirect::back()->with('success', '食券不要に設定しました。');
    }

    /**
     * Unmark meal_ticket (set back to 1)
     */
    public function unmarkMealTicket(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } elseif (Auth::user()->hasPermissionTo('shift_application.create')) {
            // allow with shift_application.create permission
        } else {
            $this->authorize('update', Shift::class);
        }

        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'date' => 'required|date',
        ]);

        $shift = Shift::where('user_id', $data['user_id'])->whereRaw('date(date) = ?', [$data['date']])->first();
        if ($shift) {
            $shift->update(['meal_ticket' => 1]);
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => '食券設定を解除しました。'], 200);
        }

        return Redirect::back()->with('success', '食券設定を解除しました。');
    }

    /**
     * Cancel a previously marked step-out for a user/date.
     */
    public function unmarkStepOut(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } elseif (Auth::user()->hasPermissionTo('shift_application.create')) {
            // allow with shift_application.create permission
        } else {
            $this->authorize('create', Shift::class);
        }

        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'date' => 'required|date',
        ]);

        $shift = Shift::where('user_id', $data['user_id'])->whereRaw('date(date) = ?', [$data['date']])->first();
        if ($shift) {
            $shift->update(['step_out' => 0]);
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => '中抜けを解除しました。'], 200);
        }

        return Redirect::back()->with('success', '中抜けを解除しました。');
    }

    /**
     * Cancel a previously marked leave for a user/date.
     * Deletes the Shift record (if any) and reapplies default shift_details for that date.
     */
    public function unmarkBreak(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } elseif (Auth::user()->hasPermissionTo('shift_application.create')) {
            // allow when user has the shift_application.create permission (align with frontend)
        } else {
            $this->authorize('create', Shift::class);
        }

        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'date' => 'required|date',
        ]);

        // remove any explicit Shift record for the date
        $shift = Shift::where('user_id', $data['user_id'])->whereRaw('date(date) = ?', [$data['date']])->first();
        if ($shift) {
            $shift->delete();
        }

        // Also remove any ShiftDetail rows tied to that user/date so nothing remains linked
        // (use raw date comparison to ignore DB time portion)
        try {
            ShiftDetail::where('user_id', $data['user_id'])->whereRaw('date(date) = ?', [Carbon::parse($data['date'])->toDateString()])->delete();
        } catch (\Exception $e) {
            // ignore failures here but log for diagnosis
            logger()->error('Failed to delete ShiftDetail on unmarkBreak: ' . $e->getMessage());
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => '休を解除しました。'], 200);
        }

        return Redirect::back()->with('success', '休を解除しました。');
    }

    /**
     * 指定ユーザー・日付の現在のシフト状態を返す（none / day / night / leave）。
     */
    protected function currentShiftState($userId, $date): string
    {
        $shift = Shift::where('user_id', $userId)->whereRaw('date(date) = ?', [$date])->first();
        if (!$shift) {
            return 'none';
        }
        return $shift->shift_type ?: 'none';
    }

    /**
     * シフトの状態変化を変更履歴（shift_change_logs）に記録する。
     * from と to が同じ（＝実質変化なし）場合は記録しない。
     */
    protected function logShiftChange($userId, $date, ?string $from, ?string $to, string $source = 'manual'): void
    {
        $from = $from ?: 'none';
        $to = $to ?: 'none';
        if ($from === $to) {
            return;
        }

        try {
            ShiftChangeLog::create([
                'causer_id' => Auth::id(),
                'user_id' => $userId,
                'shift_date' => Carbon::parse($date)->toDateString(),
                'from_state' => $from,
                'to_state' => $to,
                'source' => $source,
            ]);
        } catch (\Throwable $e) {
            \Log::error('logShiftChange failed', ['user_id' => $userId, 'date' => $date, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Find DefaultShift(s) matching weekday and shift_type, then create ShiftDetail records
     * If matching default shift exists, register a single 'work' ShiftDetail covering start/end.
     */
    protected function applyDefaultShiftDetails(int $userId, string $date, string $shiftType)
    {
        // determine weekday 0=Sunday..6=Saturday
        $d = Carbon::parse($date);
        $weekday = (int) $d->dayOfWeek;

        // Check if the date is a holiday
        $isHoliday = Holiday::where('date', $date)->exists();
        $patternType = $isHoliday ? 'holiday' : 'weekday';

        // find default shifts for weekday, shift_type, and type (holiday/weekday)
        $defaults = DefaultShift::where('day_of_week', $weekday)
            ->where('shift_type', $shiftType)
            ->where('type', $patternType)
            ->get();
        // remove existing details for that user/date to avoid duplicates (delete all types: work, break, etc.)
        ShiftDetail::where('user_id', $userId)->whereRaw('date(date) = ?', [$date])->delete();

        // If the user has default start/end times configured, prefer those and create a single work detail
        try {
            $user = User::find($userId);
            $uStart = $user && !empty($user->default_start_time) ? $user->default_start_time : null;
            $uEnd = $user && !empty($user->default_end_time) ? $user->default_end_time : null;

            // 00:00:00の場合は空とみなす
            if ($uStart === '00:00:00' || $uStart === '00:00') {
                $uStart = null;
            }
            if ($uEnd === '00:00:00' || $uEnd === '00:00') {
                $uEnd = null;
            }

            if ($uStart && $uEnd) {
                $start = Carbon::parse($date . ' ' . $uStart);
                $end = Carbon::parse($date . ' ' . $uEnd);
                if ($end->lessThanOrEqualTo($start)) {
                    $end->addDay();
                }

                ShiftDetail::create([
                    'user_id' => $userId,
                    'date' => $date,
                    'type' => 'work',
                    'start_time' => $start->toDateTimeString(),
                    'end_time' => $end->toDateTimeString(),
                    'status' => 'scheduled',
                ]);

                return;
            }
        } catch (\Exception $e) {
            // ignore and fall back to default pattern behavior below
        }

        // If no user defaults, fall back to default shift patterns. If none exist, create a zero-length placeholder.
        if ($defaults->isEmpty()) {
            $zero = Carbon::parse($date . ' 00:00:00')->toDateTimeString();
            ShiftDetail::create([
                'user_id' => $userId,
                'date' => $date,
                'type' => 'work',
                'start_time' => $zero,
                'end_time' => $zero,
                'status' => 'scheduled',
            ]);

            return;
        }

        foreach ($defaults as $df) {
            // build datetime for start/end using the date and default's time (HH:MM)
            $start = Carbon::parse($date . ' ' . $df->start_time);
            $end = Carbon::parse($date . ' ' . $df->end_time);
            // if end is before/equals start, assume shift crosses midnight -> add one day to end
            if ($end->lessThanOrEqualTo($start)) {
                $end->addDay();
            }

            ShiftDetail::create([
                'user_id' => $userId,
                'date' => $date,
                'type' => 'work',
                'start_time' => $start->toDateTimeString(),
                'end_time' => $end->toDateTimeString(),
                'status' => 'scheduled',
            ]);
        }
    }

    public function create()
    {
        // show the Inertia page for creating a shift
        if (Auth::user()->hasRole('システム管理者')) {
        } else {
            $this->authorize('create', Shift::class);
        }

        return inertia('shifts/create');
    }

    public function store(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
        } else {
            $this->authorize('create', Shift::class);
        }

        $messages = [
            'user_id.required' => 'ユーザーを選択してください。',
            'user_id.exists' => '選択されたユーザーは存在しません。',
            'date.required' => '日付は必須です。',
            'date.date' => '正しい日付を入力してください。',
            'start_time.required' => '開始日時は必須です。',
            'start_time.date_format' => '開始日時は Y-m-d H:i:s 形式で入力してください。',
            'end_time.required' => '終了日時は必須です。',
            'end_time.date_format' => '終了日時は Y-m-d H:i:s 形式で入力してください。',
            'end_time.after' => '終了日時は開始日時より後にしてください。',
        ];

        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'date' => 'required|date',
            'start_time' => 'required|date_format:Y-m-d H:i:s',
            'end_time' => 'required|date_format:Y-m-d H:i:s|after:start_time',
        ], $messages);

        $shift = Shift::create($data);

        return Redirect::route('shifts.index')->with('success', 'シフトを作成しました。');
    }

    public function show(Shift $shift)
    {
        if (Auth::user()->hasRole('システム管理者')) {
        } else {
            $this->authorize('view', $shift);
        }

        $shift->load('breaks');
        return inertia('shifts/show', ['shift' => $shift]);
    }

    public function edit(Shift $shift)
    {
        if (Auth::user()->hasRole('システム管理者')) {
        } else {
            $this->authorize('update', $shift);
        }

        $shift->load('breaks');
        return inertia('shifts/edit', ['shift' => $shift]);
    }

    public function update(Request $request, Shift $shift)
    {
        if (Auth::user()->hasRole('システム管理者')) {
        } else {
            $this->authorize('update', $shift);
        }

        $messages = [
            'start_time.required' => '開始日時は必須です。',
            'start_time.date_format' => '開始日時は Y-m-d H:i:s 形式で入力してください。',
            'end_time.required' => '終了日時は必須です。',
            'end_time.date_format' => '終了日時は Y-m-d H:i:s 形式で入力してください。',
            'end_time.after' => '終了日時は開始日時より後にしてください。',
        ];

        $data = $request->validate([
            'start_time' => 'required|date_format:Y-m-d H:i:s',
            'end_time' => 'required|date_format:Y-m-d H:i:s|after:start_time',
        ], $messages);

        $shift->update($data);

        return Redirect::route('shifts.index')->with('success', 'シフトを更新しました。');
    }

    public function destroy(Shift $shift)
    {
        if (Auth::user()->hasRole('システム管理者')) {
        } else {
            $this->authorize('delete', $shift);
        }

        $shift->delete();
        return Redirect::route('shifts.index')->with('success', 'シフトを削除しました。');
    }

    /**
     * Toggle confirmation for all work ShiftDetails on a given date.
     * POST params: date=YYYY-MM-DD, action=confirm|unconfirm (optional; toggles when absent)
     */
    public function toggleConfirmDate(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } else {
            $this->authorize('update', Shift::class);
        }

        $data = $request->validate([
            'date' => 'required|date',
            'action' => 'nullable|in:confirm,unconfirm',
        ]);

        $date = Carbon::parse($data['date'])->toDateString();
        $action = $data['action'] ?? null;

        // find all work ShiftDetails for the calendar date (use date column)
        $workDetails = ShiftDetail::whereRaw('date(date) = ?', [$date])->where('type', 'work')->get();

        if ($workDetails->isEmpty()) {
            return response()->json(['message' => '対象の勤務詳細が見つかりませんでした。', 'confirmed' => false], 200);
        }

        // decide target status: if action specified, use it; otherwise toggle based on whether any scheduled exist
        $hasScheduled = $workDetails->contains(function ($d) {
            return $d->status === 'scheduled';
        });
        $hasActual = $workDetails->contains(function ($d) {
            return $d->status === 'actual';
        });

        if ($action === 'confirm') {
            $targetStatus = 'actual';
        } elseif ($action === 'unconfirm') {
            $targetStatus = 'scheduled';
        } else {
            // toggle: if there are scheduled entries, confirm them; else unconfirm
            $targetStatus = $hasScheduled ? 'actual' : 'scheduled';
        }

        // perform update in transaction
        \DB::transaction(function () use ($workDetails, $targetStatus) {
            if ($targetStatus === 'actual') {
                // confirming: only change scheduled -> actual. Leave absent untouched.
                foreach ($workDetails as $d) {
                    if ($d->type === 'work' && $d->status === 'scheduled') {
                        $d->status = 'actual';
                        $d->save();
                    }
                }
            } else {
                // unconfirming: only change actual -> scheduled. Leave absent untouched.
                foreach ($workDetails as $d) {
                    if ($d->type === 'work' && $d->status === 'actual') {
                        $d->status = 'scheduled';
                        $d->save();
                    }
                }
            }
        });

        return response()->json(['message' => $targetStatus === 'actual' ? '勤務を確定しました。' : '勤務の確定を解除しました。', 'confirmed' => $targetStatus === 'actual'], 200);
    }

    /**
     * Apply users' preferred weekly holidays for a given month.
     * Expects POST param: month=YYYY-MM-01 (first day of month recommended)
     * For each active user with preferred_week_days (array of 0..6), create or update Shift to 'leave'
     */
    public function applyPreferredHolidays(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } else {
            $this->authorize('create', Shift::class);
        }

        $data = $request->validate([
            'month' => 'required|date',
        ]);

        try {
            $month = Carbon::parse($data['month'])->startOfMonth();
        } catch (\Exception $e) {
            return response()->json(['message' => '無効な月です。'], 400);
        }

        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();

        $viewingSeason = Season::viewing();
        $usersQuery = User::where('status', 'active')->orderByRaw('season_no IS NULL')->orderBy('season_no')->orderBy('position')->orderBy('id');
        if ($viewingSeason) {
            $usersQuery->where('season_id', $viewingSeason->id);
        }
        $users = $usersQuery->get();

        $created = 0;
        $updated = 0;

        \DB::transaction(function () use ($users, $start, $end, &$created, &$updated) {
            // iterate days of month
            $period = new \DatePeriod(new \DateTime($start->toDateString()), new \DateInterval('P1D'), (new \DateTime($end->toDateString()))->modify('+1 day'));
            // Prebuild list of dates grouped by weekday for efficiency
            $datesByWeekday = [];
            foreach ($period as $dt) {
                $ymd = $dt->format('Y-m-d');
                $wk = (int) $dt->format('w'); // 0 (Sun) - 6 (Sat)
                $datesByWeekday[$wk][] = $ymd;
            }

            foreach ($users as $u) {
                $prefsRaw = $u->preferred_week_days ?? [];

                // normalize to array: if stored as JSON string, decode it
                if (!is_array($prefsRaw) && is_string($prefsRaw)) {
                    $decoded = json_decode($prefsRaw, true);
                    if (is_array($decoded)) {
                        $prefs = $decoded;
                    } else {
                        // fallback: treat single string as one element
                        $prefs = [$prefsRaw];
                    }
                } elseif (is_array($prefsRaw)) {
                    $prefs = $prefsRaw;
                } else {
                    $prefs = (array) $prefsRaw;
                }

                if (empty($prefs)) continue;

                foreach ($prefs as $wk) {
                    $wkInt = null;
                    if (is_numeric($wk)) {
                        $wkInt = (int) $wk;
                    } else {
                        $s = strtolower(trim((string) $wk));
                        // accept English short/full names and Japanese short names
                        $map = [
                            'sun' => 0,
                            'sunday' => 0,
                            '日' => 0,
                            'mon' => 1,
                            'monday' => 1,
                            '月' => 1,
                            'tue' => 2,
                            'tues' => 2,
                            'tuesday' => 2,
                            '火' => 2,
                            'wed' => 3,
                            'wednesday' => 3,
                            '水' => 3,
                            'thu' => 4,
                            'thurs' => 4,
                            'thursday' => 4,
                            '木' => 4,
                            'fri' => 5,
                            'friday' => 5,
                            '金' => 5,
                            'sat' => 6,
                            'saturday' => 6,
                            '土' => 6,
                        ];
                        if (isset($map[$s])) $wkInt = $map[$s];
                    }

                    if ($wkInt === null) continue;

                    $dates = $datesByWeekday[$wkInt] ?? [];
                    foreach ($dates as $d) {
                        // create or update shift to 'leave'
                        $shift = Shift::where('user_id', $u->id)->whereRaw('date(date) = ?', [$d])->first();
                        if ($shift) {
                            if ($shift->shift_type !== 'leave') {
                                // delete existing details and set to leave
                                ShiftDetail::where('user_id', $u->id)->whereRaw('date(date) = ?', [$d])->delete();
                                $shift->update(['shift_type' => 'leave']);
                                $updated++;
                            }
                        } else {
                            Shift::create(['user_id' => $u->id, 'date' => $d, 'shift_type' => 'leave']);
                            // remove any details just in case
                            ShiftDetail::where('user_id', $u->id)->whereRaw('date(date) = ?', [$d])->delete();
                            $created++;
                        }
                    }
                }
            }
        });

        return response()->json(['message' => "完了しました。作成: {$created} 件、更新: {$updated} 件"], 200);
    }

    /**
     * Auto-register shifts for users based on their employment period.
     * For each active user with employment_start_date and employment_end_date,
     * create 'day' shifts for dates within their employment period and the specified month,
     * respecting their preferred weekly holidays and default work times.
     * Does not overwrite existing shifts.
     */
    public function autoRegisterEmploymentPeriod(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } else {
            $this->authorize('create', Shift::class);
        }

        $data = $request->validate([
            'month' => 'required|date',
        ]);

        try {
            $month = Carbon::parse($data['month'])->startOfMonth();
        } catch (\Exception $e) {
            return response()->json(['message' => '無効な月です。'], 400);
        }

        // Process 4 months starting from the selected month
        $monthStart = $month->copy()->startOfMonth();
        $monthEnd = $month->copy()->addMonths(3)->endOfMonth();

        $viewingSeason = Season::viewing();
        $usersQuery = User::where('status', 'active')
            ->whereNotNull('employment_start_date')
            ->orderBy('position')
            ->orderBy('id');
        if ($viewingSeason) {
            $usersQuery->where('season_id', $viewingSeason->id);
        }
        $users = $usersQuery->get();

        // 祝日一覧を取得
        $holidays = Holiday::whereBetween('date', [$monthStart, $monthEnd])
            ->pluck('date')
            ->map(function ($d) {
                return Carbon::parse($d)->toDateString();
            })
            ->toArray();

        // デフォルトシフト設定を取得
        $defaultShifts = DefaultShift::all();
        $weekdayLabels = ['日', '月', '火', '水', '木', '金', '土'];
        $today = Carbon::now()->startOfDay();

        $results = [];        // 反映できたもの（作成）
        $errors = [];         // エラー
        $skippedReasons = []; // 理由ごとの件数
        $createdCount = 0;

        $addSkip = function (string $label) use (&$skippedReasons) {
            $skippedReasons[$label] = ($skippedReasons[$label] ?? 0) + 1;
        };

        foreach ($users as $u) {
            $userName = $u->name ?? ('ID:' . $u->id);
            $empStart = $u->employment_start_date ? Carbon::parse($u->employment_start_date)->startOfDay() : null;
            $empEnd = $u->employment_end_date ? Carbon::parse($u->employment_end_date)->startOfDay() : null;

            if (!$empStart) {
                continue;
            }

            // 勤務期間と対象月の交差範囲
            $rangeStart = $empStart->gt($monthStart) ? $empStart->copy() : $monthStart->copy();
            $rangeEnd = $empEnd && $empEnd->lt($monthEnd) ? $empEnd->copy() : $monthEnd->copy();

            if ($rangeStart->gt($rangeEnd)) {
                continue; // 重なりなし
            }

            $preferred = $this->normalizePreferredWeekdays($u);

            $period = new \DatePeriod(
                new \DateTime($rangeStart->toDateString()),
                new \DateInterval('P1D'),
                (new \DateTime($rangeEnd->toDateString()))->modify('+1 day')
            );

            foreach ($period as $dt) {
                $ymd = $dt->format('Y-m-d');
                $wk = (int) $dt->format('w'); // 0 (Sun) - 6 (Sat)

                try {
                    // 過去日（当日含む）はスキップ
                    if (Carbon::parse($ymd)->startOfDay()->lte($today)) {
                        $addSkip('過去日のためスキップ');
                        continue;
                    }

                    // 固定休はスキップ
                    if (in_array($wk, $preferred, true)) {
                        $addSkip('固定休のためスキップ');
                        continue;
                    }

                    // 既存シフトは上書きしない
                    $existingShift = Shift::where('user_id', $u->id)->whereRaw('date(date) = ?', [$ymd])->first();
                    if ($existingShift) {
                        $addSkip('既に登録済み');
                        continue;
                    }

                    // 勤務時間を決定
                    $useDefaultShift = (
                        (!$u->default_start_time || $u->default_start_time === '00:00' || $u->default_start_time === '00:00:00') &&
                        (!$u->default_end_time || $u->default_end_time === '00:00' || $u->default_end_time === '00:00:00')
                    );

                    $startTime = null;
                    $endTime = null;
                    if ($useDefaultShift) {
                        $patternType = in_array($ymd, $holidays, true) ? 'holiday' : 'weekday';
                        foreach ($defaultShifts as $ds) {
                            if ((int) $ds->day_of_week === $wk && $ds->shift_type === 'day' && $ds->type === $patternType) {
                                $startTime = $ds->start_time ?? null;
                                $endTime = $ds->end_time ?? null;
                                break;
                            }
                        }
                        if (!$startTime || !$endTime) {
                            $startTime = '09:00';
                            $endTime = '18:00';
                        }
                    } else {
                        $startTime = $u->default_start_time ?? '09:00';
                        $endTime = $u->default_end_time ?? '18:00';
                    }

                    \DB::transaction(function () use ($u, $ymd, $startTime, $endTime) {
                        $shift = Shift::create([
                            'user_id' => $u->id,
                            'date' => $ymd,
                            'shift_type' => 'day',
                        ]);
                        ShiftDetail::create([
                            'shift_id' => $shift->id,
                            'user_id' => $u->id,
                            'date' => $ymd,
                            'type' => 'work',
                            'status' => 'scheduled',
                            'start_time' => $ymd . ' ' . $startTime,
                            'end_time' => $ymd . ' ' . $endTime,
                        ]);
                    });

                    $createdCount++;
                    $this->logShiftChange($u->id, $ymd, 'none', 'day', 'auto_register');
                    $results[] = [
                        'user_id' => $u->id,
                        'user_name' => $userName,
                        'date' => $ymd,
                        'weekday' => $weekdayLabels[$wk] ?? '',
                        'detail' => '昼勤務 ' . substr((string) $startTime, 0, 5) . '〜' . substr((string) $endTime, 0, 5),
                    ];
                } catch (\Throwable $e) {
                    \Log::error('autoRegisterEmploymentPeriod failed', ['user_id' => $u->id, 'date' => $ymd, 'error' => $e->getMessage()]);
                    $errors[] = [
                        'user_id' => $u->id,
                        'user_name' => $userName,
                        'date' => $ymd,
                        'message' => '登録エラー: ' . $e->getMessage(),
                    ];
                }
            }
        }

        $skippedTotal = array_sum($skippedReasons);

        return response()->json([
            'message' => "自動登録が完了しました。作成: {$createdCount} 件 / スキップ: {$skippedTotal} 件 / エラー: " . count($errors) . ' 件',
            'summary' => [
                'created' => $createdCount,
                'skipped' => $skippedTotal,
                'errors' => count($errors),
            ],
            'results' => $results,
            'skipped' => $skippedReasons,
            'errors' => $errors,
        ], 200);
    }

    /**
     * ユーザーの固定休希望（preferred_week_days）を 0(日)〜6(土) の整数配列へ正規化する。
     */
    protected function normalizePreferredWeekdays($user): array
    {
        $prefsRaw = $user->preferred_week_days ?? [];
        if (!is_array($prefsRaw) && is_string($prefsRaw)) {
            $decoded = json_decode($prefsRaw, true);
            $prefs = is_array($decoded) ? $decoded : [$prefsRaw];
        } elseif (is_array($prefsRaw)) {
            $prefs = $prefsRaw;
        } else {
            $prefs = (array) $prefsRaw;
        }

        $map = [
            'sun' => 0, 'sunday' => 0, '日' => 0,
            'mon' => 1, 'monday' => 1, '月' => 1,
            'tue' => 2, 'tues' => 2, 'tuesday' => 2, '火' => 2,
            'wed' => 3, 'wednesday' => 3, '水' => 3,
            'thu' => 4, 'thurs' => 4, 'thursday' => 4, '木' => 4,
            'fri' => 5, 'friday' => 5, '金' => 5,
            'sat' => 6, 'saturday' => 6, '土' => 6,
        ];

        $out = [];
        foreach ($prefs as $wk) {
            if (is_numeric($wk)) {
                $out[] = (int) $wk;
                continue;
            }
            $s = strtolower(trim((string) $wk));
            if (isset($map[$s])) {
                $out[] = $map[$s];
            }
        }

        return $out;
    }

    /**
     * 選択されたユーザー×日付に自動登録を行う（サーバー側一括処理）。
     * 1件ずつ try/catch で処理し、反映結果・スキップ理由・エラーを詳細に返す。
     * 1件の失敗で全体がロールバックされないよう、登録は1件ごとにトランザクション化する。
     * Expects POST params: user_ids (array), dates (array)
     */
    public function autoRegisterSelected(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } else {
            $this->authorize('create', Shift::class);
        }

        $data = $request->validate([
            'user_ids' => 'required|array',
            'user_ids.*' => 'integer|exists:users,id',
            'dates' => 'required|array',
            'dates.*' => 'date',
        ]);

        $userIds = array_values(array_unique(array_map('intval', $data['user_ids'])));
        $dates = array_values(array_unique(array_map(function ($d) {
            return Carbon::parse($d)->toDateString();
        }, $data['dates'])));

        // 対象ユーザー（在籍中のみ）を id で引けるように
        $users = User::whereIn('id', $userIds)
            ->where('status', 'active')
            ->get()
            ->keyBy('id');

        // 祝日
        $minDate = min($dates);
        $maxDate = max($dates);
        $holidays = Holiday::whereBetween('date', [$minDate, $maxDate])
            ->pluck('date')
            ->map(function ($d) {
                return Carbon::parse($d)->toDateString();
            })
            ->toArray();

        $defaultShifts = DefaultShift::all();
        $weekdayLabels = ['日', '月', '火', '水', '木', '金', '土'];
        $today = Carbon::now()->startOfDay();

        $results = [];        // 反映できたもの（作成）
        $errors = [];         // エラー
        $skippedReasons = []; // 理由ごとの件数
        $createdCount = 0;

        $addSkip = function (string $label) use (&$skippedReasons) {
            $skippedReasons[$label] = ($skippedReasons[$label] ?? 0) + 1;
        };

        foreach ($userIds as $uid) {
            $u = $users->get($uid);
            $userName = $u->name ?? ('ID:' . $uid);

            if (!$u) {
                foreach ($dates as $ymd) {
                    $errors[] = [
                        'user_id' => $uid,
                        'user_name' => $userName,
                        'date' => $ymd,
                        'message' => '対象ユーザーが見つからない、または在籍中ではありません',
                    ];
                }
                continue;
            }

            $preferred = $this->normalizePreferredWeekdays($u);
            $empStart = $u->employment_start_date ? Carbon::parse($u->employment_start_date)->startOfDay() : null;
            $empEnd = $u->employment_end_date ? Carbon::parse($u->employment_end_date)->startOfDay() : null;

            foreach ($dates as $ymd) {
                try {
                    $dt = Carbon::parse($ymd)->startOfDay();
                    $wk = (int) $dt->dayOfWeek;

                    if ($dt->lte($today)) {
                        $addSkip('過去日のためスキップ');
                        continue;
                    }
                    if (in_array($wk, $preferred, true)) {
                        $addSkip('固定休のためスキップ');
                        continue;
                    }
                    if ($empStart && $dt->lt($empStart)) {
                        $addSkip('勤務開始日より前');
                        continue;
                    }
                    if ($empEnd && $dt->gt($empEnd)) {
                        $addSkip('勤務終了日より後');
                        continue;
                    }

                    $existing = Shift::where('user_id', $uid)->whereRaw('date(date) = ?', [$ymd])->first();
                    if ($existing) {
                        $addSkip('既に登録済み');
                        continue;
                    }

                    // 勤務時間を決定
                    $useDefaultShift = (
                        (!$u->default_start_time || $u->default_start_time === '00:00' || $u->default_start_time === '00:00:00') &&
                        (!$u->default_end_time || $u->default_end_time === '00:00' || $u->default_end_time === '00:00:00')
                    );

                    $startTime = null;
                    $endTime = null;
                    if ($useDefaultShift) {
                        $patternType = in_array($ymd, $holidays, true) ? 'holiday' : 'weekday';
                        foreach ($defaultShifts as $ds) {
                            if ((int) $ds->day_of_week === $wk && $ds->shift_type === 'day' && $ds->type === $patternType) {
                                $startTime = $ds->start_time ?? null;
                                $endTime = $ds->end_time ?? null;
                                break;
                            }
                        }
                        if (!$startTime || !$endTime) {
                            $startTime = '09:00';
                            $endTime = '18:00';
                        }
                    } else {
                        $startTime = $u->default_start_time ?? '09:00';
                        $endTime = $u->default_end_time ?? '18:00';
                    }

                    \DB::transaction(function () use ($uid, $ymd, $startTime, $endTime) {
                        $shift = Shift::create([
                            'user_id' => $uid,
                            'date' => $ymd,
                            'shift_type' => 'day',
                        ]);
                        ShiftDetail::create([
                            'shift_id' => $shift->id,
                            'user_id' => $uid,
                            'date' => $ymd,
                            'type' => 'work',
                            'status' => 'scheduled',
                            'start_time' => $ymd . ' ' . $startTime,
                            'end_time' => $ymd . ' ' . $endTime,
                        ]);
                    });

                    $createdCount++;
                    $this->logShiftChange($uid, $ymd, 'none', 'day', 'auto_register_selected');
                    $results[] = [
                        'user_id' => $uid,
                        'user_name' => $userName,
                        'date' => $ymd,
                        'weekday' => $weekdayLabels[$wk] ?? '',
                        'detail' => '昼勤務 ' . substr((string) $startTime, 0, 5) . '〜' . substr((string) $endTime, 0, 5),
                    ];
                } catch (\Throwable $e) {
                    \Log::error('autoRegisterSelected failed', ['user_id' => $uid, 'date' => $ymd, 'error' => $e->getMessage()]);
                    $errors[] = [
                        'user_id' => $uid,
                        'user_name' => $userName,
                        'date' => $ymd,
                        'message' => '登録エラー: ' . $e->getMessage(),
                    ];
                }
            }
        }

        $skippedTotal = array_sum($skippedReasons);

        return response()->json([
            'message' => "自動登録が完了しました。作成: {$createdCount} 件 / スキップ: {$skippedTotal} 件 / エラー: " . count($errors) . ' 件',
            'summary' => [
                'created' => $createdCount,
                'skipped' => $skippedTotal,
                'errors' => count($errors),
            ],
            'results' => $results,
            'skipped' => $skippedReasons,
            'errors' => $errors,
        ], 200);
    }

    /**
     * 選択されたユーザー×日付の出勤（昼/夜）を空欄にする（サーバー側一括処理）。
     * 「休」は対象外。1件ずつ try/catch で処理し、反映結果・スキップ理由・エラーを返す。
     * Expects POST params: user_ids (array), dates (array)
     */
    public function clearSelected(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } else {
            $this->authorize('create', Shift::class);
        }

        $data = $request->validate([
            'user_ids' => 'required|array',
            'user_ids.*' => 'integer|exists:users,id',
            'dates' => 'required|array',
            'dates.*' => 'date',
        ]);

        $userIds = array_values(array_unique(array_map('intval', $data['user_ids'])));
        $dates = array_values(array_unique(array_map(function ($d) {
            return Carbon::parse($d)->toDateString();
        }, $data['dates'])));

        $users = User::whereIn('id', $userIds)->get()->keyBy('id');
        $weekdayLabels = ['日', '月', '火', '水', '木', '金', '土'];

        $results = [];
        $errors = [];
        $skippedReasons = [];
        $clearedCount = 0;

        $addSkip = function (string $label) use (&$skippedReasons) {
            $skippedReasons[$label] = ($skippedReasons[$label] ?? 0) + 1;
        };

        foreach ($userIds as $uid) {
            $u = $users->get($uid);
            $userName = $u->name ?? ('ID:' . $uid);

            foreach ($dates as $ymd) {
                try {
                    $shift = Shift::where('user_id', $uid)->whereRaw('date(date) = ?', [$ymd])->first();
                    if (!$shift) {
                        $addSkip('登録なし');
                        continue;
                    }
                    if ($shift->shift_type === 'leave') {
                        $addSkip('休のためスキップ');
                        continue;
                    }

                    $clearedType = $shift->shift_type;

                    \DB::transaction(function () use ($uid, $ymd, $shift) {
                        ShiftDetail::where('user_id', $uid)->whereRaw('date(date) = ?', [$ymd])->delete();
                        $shift->delete();
                    });

                    $clearedCount++;
                    $this->logShiftChange($uid, $ymd, $clearedType, 'none', 'clear_selected');
                    $wk = (int) Carbon::parse($ymd)->dayOfWeek;
                    $results[] = [
                        'user_id' => $uid,
                        'user_name' => $userName,
                        'date' => $ymd,
                        'weekday' => $weekdayLabels[$wk] ?? '',
                        'detail' => ($clearedType === 'night' ? '夜勤務' : '昼勤務') . 'を削除',
                    ];
                } catch (\Throwable $e) {
                    \Log::error('clearSelected failed', ['user_id' => $uid, 'date' => $ymd, 'error' => $e->getMessage()]);
                    $errors[] = [
                        'user_id' => $uid,
                        'user_name' => $userName,
                        'date' => $ymd,
                        'message' => '削除エラー: ' . $e->getMessage(),
                    ];
                }
            }
        }

        $skippedTotal = array_sum($skippedReasons);

        return response()->json([
            'message' => "空欄処理が完了しました。削除: {$clearedCount} 件 / スキップ: {$skippedTotal} 件 / エラー: " . count($errors) . ' 件',
            'summary' => [
                'cleared' => $clearedCount,
                'skipped' => $skippedTotal,
                'errors' => count($errors),
            ],
            'results' => $results,
            'skipped' => $skippedReasons,
            'errors' => $errors,
        ], 200);
    }

    /**
     * Toggle publish status for a specific date
     * Expects POST param: date=YYYY-MM-DD
     */
    public function togglePublishDate(Request $request)
    {
        if (Auth::user()->hasRole('システム管理者')) {
            // bypass
        } else {
            $this->authorize('create', Shift::class);
        }

        $data = $request->validate([
            'date' => 'required|date',
        ]);

        try {
            $date = Carbon::parse($data['date'])->toDateString();
        } catch (\Exception $e) {
            return response()->json(['message' => '無効な日付です。'], 400);
        }

        // Get all shifts for this date
        $shifts = Shift::whereRaw('date(date) = ?', [$date])->get();

        if ($shifts->isEmpty()) {
            return response()->json(['message' => 'この日付にシフトが登録されていません。', 'is_published' => false], 400);
        }

        // Check current publish status (if any shift is published, we'll unpublish; otherwise publish all)
        $hasPublished = $shifts->where('is_published', true)->isNotEmpty();
        $newStatus = !$hasPublished;

        // Update all shifts for this date
        \DB::transaction(function () use ($date, $newStatus) {
            Shift::whereRaw('date(date) = ?', [$date])->update(['is_published' => $newStatus]);

            // If publishing (newStatus = true), also publish any shifts created on this date after the publish action
            // This is handled in the store/bulkUpdate methods below
        });

        return response()->json([
            'message' => $newStatus ? 'シフトを公開しました。' : 'シフトの公開を解除しました。',
            'is_published' => $newStatus
        ], 200);
    }

    /**
     * Export shift details as CSV for a date range.
     */
    public function exportCsv(Request $request)
    {
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');

        if (!$startDate || !$endDate) {
            return response()->json(['error' => '開始日と終了日を指定してください。'], 400);
        }

        try {
            $start = Carbon::parse($startDate);
            $end = Carbon::parse($endDate);

            // Build CSV header (same as daily timeline)
            $csv = "\xEF\xBB\xBF"; // UTF-8 BOM
            $csv .= "勤務日,ユーザーID,ユーザー名,空欄,出勤時刻,退勤時刻,,,休憩1開始時刻,休憩1終了時刻,,,休憩2開始時刻,休憩2復帰時刻,,,勤務時間(h),,,休憩時間(h),\n";

            // Loop through each date in the range
            $currentDate = $start->copy();
            while ($currentDate->lte($end)) {
                $dateStr = $currentDate->toDateString();
                $startOfDay = $currentDate->copy()->startOfDay()->toDateTimeString();
                $endOfDay = $currentDate->copy()->endOfDay()->toDateTimeString();

                // Get work shifts for this date (type='work', exclude absent)
                // Use start_time date as the work date (same logic as daily timeline)
                $workShifts = ShiftDetail::with('user')
                    ->where('type', 'work')
                    ->where(function ($q) {
                        $q->where('status', '!=', 'absent')
                            ->orWhereNull('status');
                    })
                    ->whereRaw('DATE(start_time) = ?', [$dateStr])
                    ->get();

                // Get user IDs who are absent on this date
                $absentUserIds = ShiftDetail::where('type', 'work')
                    ->where('status', 'absent')
                    ->whereRaw('DATE(start_time) = ?', [$dateStr])
                    ->pluck('user_id')
                    ->toArray();

                // Get all breaks for this date (type='break', status='actual', exclude absent users)
                $allBreaks = ShiftDetail::where('type', 'break')
                    ->where('status', 'actual')
                    ->whereNotIn('user_id', $absentUserIds)
                    ->whereRaw('DATE(COALESCE(start_time, date)) = ?', [$dateStr])
                    ->orderBy('start_time')
                    ->get();

                // Process each work shift
                foreach ($workShifts as $shift) {
                    $userPosition = $shift->user ? $shift->user->position : $shift->user_id;
                    $userName = $shift->user ? $shift->user->name : '';
                    $workDate = $currentDate->format('Y/m/d');

                    // Format times as yyyy/mm/dd hh:mi:ss
                    $startTime = $shift->start_time ? Carbon::parse($shift->start_time)->format('Y/m/d H:i:s') : '';
                    $endTime = $shift->end_time ? Carbon::parse($shift->end_time)->format('Y/m/d H:i:s') : '';

                    // Get breaks for this user
                    $userBreaks = $allBreaks->where('user_id', $shift->user_id)->values();

                    $break1Start = $userBreaks->get(0) && $userBreaks->get(0)->start_time
                        ? Carbon::parse($userBreaks->get(0)->start_time)->format('Y/m/d H:i:s') : '';
                    $break1End = $userBreaks->get(0) && $userBreaks->get(0)->end_time
                        ? Carbon::parse($userBreaks->get(0)->end_time)->format('Y/m/d H:i:s') : '';
                    $break2Start = $userBreaks->get(1) && $userBreaks->get(1)->start_time
                        ? Carbon::parse($userBreaks->get(1)->start_time)->format('Y/m/d H:i:s') : '';
                    $break2End = $userBreaks->get(1) && $userBreaks->get(1)->end_time
                        ? Carbon::parse($userBreaks->get(1)->end_time)->format('Y/m/d H:i:s') : '';

                    // Calculate work hours
                    $workHours = '';
                    if ($shift->start_time && $shift->end_time) {
                        $startCarbon = Carbon::parse($shift->start_time);
                        $endCarbon = Carbon::parse($shift->end_time);
                        $diffMinutes = $startCarbon->diffInMinutes($endCarbon);
                        $workHours = number_format($diffMinutes / 60, 2);
                    }

                    // Calculate total break hours
                    $breakHours = '';
                    if ($userBreaks->count() > 0) {
                        $totalBreakMinutes = 0;
                        foreach ($userBreaks as $break) {
                            if ($break->start_time && $break->end_time) {
                                $breakStart = Carbon::parse($break->start_time);
                                $breakEnd = Carbon::parse($break->end_time);
                                $totalBreakMinutes += $breakStart->diffInMinutes($breakEnd);
                            }
                        }
                        $breakHours = number_format($totalBreakMinutes / 60, 2);
                    }

                    // Build CSV row
                    $row = [
                        $workDate,
                        $userPosition,
                        $userName,
                        '', // 空欄
                        $startTime,
                        $endTime,
                        '',
                        '', // 空欄2つ
                        $break1Start,
                        $break1End,
                        '',
                        '', // 空欄2つ
                        $break2Start,
                        $break2End,
                        '',
                        '', // 空欄2つ
                        $workHours,
                        '',
                        '', // 空欄2つ
                        $breakHours,
                        '',
                    ];
                    $csv .= implode(',', $row) . "\n";
                }

                $currentDate->addDay();
            }

            // Format filename as シフト_yyyymmdd_yyyymmdd.csv
            $startDateFormatted = str_replace('-', '', $startDate);
            $endDateFormatted = str_replace('-', '', $endDate);
            $filename = "シフト_{$startDateFormatted}_{$endDateFormatted}.csv";

            return response($csv, 200)
                ->header('Content-Type', 'text/csv; charset=UTF-8')
                ->header('Content-Disposition', "attachment; filename=\"{$filename}\"");
        } catch (\Exception $e) {
            \Log::error('CSV export error: ' . $e->getMessage());
            return response()->json(['error' => 'CSVのエクスポートに失敗しました。: ' . $e->getMessage()], 500);
        }
    }
}
