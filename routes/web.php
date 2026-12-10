<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\UserController; // UserControllerをインポート
use App\Http\Controllers\PostController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use App\Http\Middleware\EnsureNotRetired;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Controllers\Auth\RegisteredUserController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// ルートURLにアクセスされたら、ログイン画面にリダイレクト
Route::get('/', function () {
    return redirect()->route('login');
});

Route::get('/dashboard', function () {
    // Get today's date
    $today = \Carbon\Carbon::today();

    // Get published shifts for today
    $publishedShifts = \App\Models\Shift::with('user')
        ->where('is_published', true)
        ->whereRaw('date(date) = ?', [$today->toDateString()])
        ->join('users', 'shifts.user_id', '=', 'users.id')
        ->orderBy('users.position', 'asc')
        ->select('shifts.*')
        ->get();

    // Get published dates for calendar (current month)
    $monthStart = $today->copy()->startOfMonth();
    $monthEnd = $today->copy()->endOfMonth();
    $publishedDates = \App\Models\Shift::where('is_published', true)
        ->whereBetween('date', [$monthStart, $monthEnd])
        ->get()
        ->pluck('date')
        ->map(fn($d) => \Carbon\Carbon::parse($d)->toDateString())
        ->unique()
        ->values()
        ->toArray();

    return Inertia::render('dashboard', [
        'publishedShifts' => $publishedShifts,
        'publishedDates' => $publishedDates,
    ]);
})->middleware(['auth', 'verified'])->name('dashboard');



Route::middleware(['auth', EnsureNotRetired::class, EnsurePasswordChanged::class])->group(function () {
    // Route::get('register', [RegisteredUserController::class, 'create'])
    //     ->name('register');

    Route::post('register', [RegisteredUserController::class, 'store']);

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // --- ユーザー管理ルート ---
    // 権限ミドルウェアは後で追加することを想定 (e.g., ->middleware('can:manage-users'))
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
    // CSVサンプルダウンロード（{user}ルートより前に配置）
    Route::get('/users/download-sample-csv', [UserController::class, 'downloadSampleCsv'])->name('users.download_sample_csv');
    // CSV一括登録
    Route::post('/users/import-csv', [UserController::class, 'importCsv'])->name('users.import_csv');
    // JSON API: ページネーションされたユーザー一覧（無限スクロール用）
    Route::get('/users/api', [UserController::class, 'apiIndex'])->name('users.api');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    // 作成後に表示する認証情報ページ
    Route::get('/users/credentials', [UserController::class, 'credentials'])->name('users.credentials');
    // ユーザー詳細ページ（モーダルではなく別ページ）
    Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
    // POST route for sending temporary credentials via email (used by frontend fetch)
    Route::post('/users/{user}/credentials/send', [UserController::class, 'sendCredentials'])->name('users.credentials.send');
    // Allow sending credentials by email when the page does not have a user id (credentials page)
    Route::post('/users/credentials/send', [UserController::class, 'sendCredentialsByEmail'])->name('users.credentials.send.by_email');
    // Regenerate temporary password for a user (AJAX)
    Route::post('/users/{user}/credentials/regenerate', [UserController::class, 'regenerateTemporaryPassword'])->name('users.credentials.regenerate');
    // 編集・更新・削除のルートを追加
    Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
    Route::patch('/users/{user}', [UserController::class, 'update'])->name('users.update');
    // Accept POST for update to support clients that send POST instead of PATCH (e.g. Inertia.post with _method)
    Route::post('/users/{user}', [UserController::class, 'update'])->name('users.update.post');
    // quick status update from users list badge
    Route::post('/users/{user}/status', [UserController::class, 'updateStatus'])->name('users.update_status');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    // ユーザー統計ページ（shifts 配下のパスに移動）
    Route::get('/shifts/user-stats', [UserController::class, 'stats'])->name('shifts.user-stats');

    // --- 経理向け画面 ---
    Route::get('/accounting', [\App\Http\Controllers\AccountingController::class, 'index'])->name('accounting.index');
    Route::get('/accounting/daily-detail', [\App\Http\Controllers\AccountingController::class, 'dailyDetail'])->name('accounting.daily_detail');

    // --- 貸出物マスタ管理ルート ---
    Route::get('/rental-items', [App\Http\Controllers\RentalItemController::class, 'index'])->name('rental-items.index');
    Route::get('/rental-items/create', [App\Http\Controllers\RentalItemController::class, 'create'])->name('rental-items.create');
    Route::post('/rental-items', [App\Http\Controllers\RentalItemController::class, 'store'])->name('rental-items.store');
    Route::get('/rental-items/{rentalItem}/edit', [App\Http\Controllers\RentalItemController::class, 'edit'])->name('rental-items.edit');
    Route::patch('/rental-items/{rentalItem}', [App\Http\Controllers\RentalItemController::class, 'update'])->name('rental-items.update');
    Route::delete('/rental-items/{rentalItem}', [App\Http\Controllers\RentalItemController::class, 'destroy'])->name('rental-items.destroy');
    Route::post('/api/rental-items/reorder', [App\Http\Controllers\RentalItemController::class, 'reorder'])->name('rental-items.reorder');


    // --- 管理画面（Inertiaページ） ---
    Route::inertia('/admin/roles', 'admin/roles')->name('admin.roles');
    Route::inertia('/admin/roles/create', 'admin/roles/create')->name('admin.roles.create');
    Route::inertia('/admin/roles/{role}/edit', 'admin/roles/[id]/edit')->name('admin.roles.edit');
    Route::inertia('/admin/role-permissions', 'admin/role-permissions')->name('admin.role-permissions');
    Route::inertia('/admin/user-roles', 'admin/user-roles')->name('admin.user-roles');

    // --- 管理: その他設定（グローバル設定） ---
    Route::get('/admin/other-settings', [App\Http\Controllers\OtherSettingController::class, 'index'])->name('admin.other-settings.index');
    Route::patch('/admin/other-settings', [App\Http\Controllers\OtherSettingController::class, 'update'])->name('admin.other-settings.update');

    // --- シーズン切り替え（全認証ユーザー向け） ---
    Route::post('/season/switch', [App\Http\Controllers\SeasonSwitchController::class, 'store'])->name('season.switch');

    // --- 管理: シーズン管理 ---
    Route::get('/admin/seasons', [App\Http\Controllers\Admin\SeasonController::class, 'index'])->name('admin.seasons.index');
    Route::post('/admin/seasons', [App\Http\Controllers\Admin\SeasonController::class, 'store'])->name('admin.seasons.store');
    Route::post('/admin/seasons/{season}/end', [App\Http\Controllers\Admin\SeasonController::class, 'end'])->name('admin.seasons.end');
    Route::post('/admin/seasons/{season}/activate', [App\Http\Controllers\Admin\SeasonController::class, 'activate'])->name('admin.seasons.activate');
    Route::get('/admin/seasons/{season}/users', [App\Http\Controllers\Admin\SeasonController::class, 'users'])->name('admin.seasons.users');
    Route::post('/admin/seasons/{season}/import-users', [App\Http\Controllers\Admin\SeasonController::class, 'importUsers'])->name('admin.seasons.import_users');

    // --- 管理: デフォルトシフト設定 ---
    Route::get('/admin/default-shifts', [App\Http\Controllers\DefaultShiftController::class, 'index'])->name('admin.default-shifts.index');
    Route::get('/admin/default-shifts/create', [App\Http\Controllers\DefaultShiftController::class, 'create'])->name('admin.default-shifts.create');
    Route::post('/admin/default-shifts', [App\Http\Controllers\DefaultShiftController::class, 'store'])->name('admin.default-shifts.store');
    Route::get('/admin/default-shifts/{default_shift}/edit', [App\Http\Controllers\DefaultShiftController::class, 'edit'])->name('admin.default-shifts.edit');
    Route::patch('/admin/default-shifts/{default_shift}', [App\Http\Controllers\DefaultShiftController::class, 'update'])->name('admin.default-shifts.update');
    Route::delete('/admin/default-shifts/{default_shift}', [App\Http\Controllers\DefaultShiftController::class, 'destroy'])->name('admin.default-shifts.destroy');

    // --- 管理: ユーザー別休暇上限設定 ---
    Route::get('/admin/user-shift-settings', [App\Http\Controllers\UserShiftSettingController::class, 'index'])->name('admin.user-shift-settings.index');
    Route::get('/admin/user-shift-settings/create', [App\Http\Controllers\UserShiftSettingController::class, 'create'])->name('admin.user-shift-settings.create');
    Route::post('/admin/user-shift-settings', [App\Http\Controllers\UserShiftSettingController::class, 'store'])->name('admin.user-shift-settings.store');
    Route::get('/admin/user-shift-settings/{user_shift_setting}/edit', [App\Http\Controllers\UserShiftSettingController::class, 'edit'])->name('admin.user-shift-settings.edit');
    Route::patch('/admin/user-shift-settings/{user_shift_setting}', [App\Http\Controllers\UserShiftSettingController::class, 'update'])->name('admin.user-shift-settings.update');
    Route::delete('/admin/user-shift-settings/{user_shift_setting}', [App\Http\Controllers\UserShiftSettingController::class, 'destroy'])->name('admin.user-shift-settings.destroy');

    // --- シフト管理 ---
    // 専用の日間タイムラインページ（クエリ or param で日付指定）
    Route::get('/shifts/daily', [App\Http\Controllers\ShiftController::class, 'daily'])->name('shifts.daily');

    // 日別の昼/夜 出勤人数（昨年参考カレンダー用, JSON）
    Route::get('/shifts/attendance-counts', [App\Http\Controllers\ShiftController::class, 'attendanceCounts'])->name('shifts.attendance_counts');

    // CSV エクスポート（期間指定）
    Route::get('/shifts/export-csv', [App\Http\Controllers\ShiftController::class, 'exportCsv'])->name('shifts.export-csv');

    Route::resource('shifts', App\Http\Controllers\ShiftController::class)->only([
        'index',
        'create',
        'store',
        'show',
        'edit',
        'update',
        'destroy'
    ]);

    // バルク更新エンドポイント（カレンダーからまとめて更新する用）
    Route::post('/shifts/bulk-update', [App\Http\Controllers\ShiftController::class, 'bulkUpdate'])->name('shifts.bulk_update');
    // 即時休にする（Shift + ShiftDetail(type=break) を作る）
    Route::post('/shifts/mark-break', [App\Http\Controllers\ShiftController::class, 'markBreak'])->name('shifts.mark_break');
    // 既に休がある日を解除する（休のキャンセル）
    Route::post('/shifts/unmark-break', [App\Http\Controllers\ShiftController::class, 'unmarkBreak'])->name('shifts.unmark_break');
    // 中抜けをマーク/解除する（step_outフラグ）
    Route::post('/shifts/mark-step-out', [App\Http\Controllers\ShiftController::class, 'markStepOut'])->name('shifts.mark_step_out');
    Route::post('/shifts/unmark-step-out', [App\Http\Controllers\ShiftController::class, 'unmarkStepOut'])->name('shifts.unmark_step_out');
    // 食券不要をマーク/解除
    Route::post('/shifts/mark-meal-ticket', [App\Http\Controllers\ShiftController::class, 'markMealTicket'])->name('shifts.mark_meal_ticket');
    Route::post('/shifts/unmark-meal-ticket', [App\Http\Controllers\ShiftController::class, 'unmarkMealTicket'])->name('shifts.unmark_meal_ticket');
    // シフト毎のポジションを設定 (snowboard|ski)
    Route::post('/shifts/mark-position', [App\Http\Controllers\ShiftController::class, 'markPosition'])->name('shifts.mark_position');

    // Toggle confirm/unconfirm for all scheduled work ShiftDetails on a date
    Route::post('/shifts/toggle-confirm-date', [App\Http\Controllers\ShiftController::class, 'toggleConfirmDate'])->name('shifts.toggle_confirm_date');

    // 10分休憩の記録・削除
    Route::post('/short-breaks', [App\Http\Controllers\ShortBreakController::class, 'store'])->name('short_breaks.store');
    Route::delete('/short-breaks', [App\Http\Controllers\ShortBreakController::class, 'destroy'])->name('short_breaks.destroy');

    // Apply preferred weekly holidays for a month: create 'leave' shifts on users' preferred_week_days
    Route::post('/shifts/apply-preferred-holidays', [App\Http\Controllers\ShiftController::class, 'applyPreferredHolidays'])->name('shifts.apply_preferred_holidays');

    // Auto-register shifts for users based on their employment period
    Route::post('/shifts/auto-register-employment-period', [App\Http\Controllers\ShiftController::class, 'autoRegisterEmploymentPeriod'])->name('shifts.auto_register_employment_period');

    // Auto-register shifts for selected users and dates
    Route::post('/shifts/auto-register-selected', [App\Http\Controllers\ShiftController::class, 'autoRegisterSelected'])->name('shifts.auto_register_selected');

    // Clear (empty) shifts for selected users and dates
    Route::post('/shifts/clear-selected', [App\Http\Controllers\ShiftController::class, 'clearSelected'])->name('shifts.clear_selected');

    // Toggle publish status for a specific date
    Route::post('/shifts/toggle-publish-date', [App\Http\Controllers\ShiftController::class, 'togglePublishDate'])->name('shifts.toggle_publish_date');

    // My Shifts - View own shifts calendar
    Route::get('/my-shifts', [App\Http\Controllers\MyShiftController::class, 'index'])->name('my-shifts.index');

    // ShiftDetail 単体更新（開始/終了時刻の編集）
    Route::patch('/shift-details/{shift_detail}', [App\Http\Controllers\ShiftDetailController::class, 'update'])->name('shift-details.update');
    // ShiftDetail 作成（休憩などの勤務詳細を追加）
    Route::post('/shift-details', [App\Http\Controllers\ShiftDetailController::class, 'store'])->name('shift-details.store');
    // ShiftDetail 削除（勤務詳細の削除）
    Route::delete('/shift-details/{shift_detail}', [App\Http\Controllers\ShiftDetailController::class, 'destroy'])->name('shift-details.destroy');

    // Lightweight JSON API to fetch shiftDetails for a date (used by frontend optimistic replacement)
    Route::get('/shift-details/api', [App\Http\Controllers\ShiftDetailController::class, 'apiIndex'])->name('shift-details.api');

    // --- 休暇申請（シフト申請） ---
    Route::resource('shift-applications', App\Http\Controllers\ShiftApplicationController::class)->only([
        'index',
        'create',
        'store',
        'show',
        'update',
        'destroy'
    ]);

    // --- 掲示板（Inertia pages） ---
    Route::inertia('/posts', 'posts/index')->name('posts.index');
    Route::inertia('/posts/create', 'posts/create')->name('posts.create');
    // タスク・予定（Inertia page）
    Route::inertia('/tasks', 'tasks/index')->name('tasks.index');
    // タスク カレンダー表示 (コントローラ経由で祝日を渡す)
    Route::get('/tasks/calendar', [\App\Http\Controllers\TaskCalendarController::class, 'index'])->name('tasks.calendar');
    // タスクカテゴリ管理（在庫カテゴリと同様の画面構成）
    Route::prefix('tasks')->name('tasks.')->group(function () {
        Route::get('categories', [\App\Http\Controllers\TaskCategoryPageController::class, 'index'])->name('categories.index');
        Route::get('categories/create', [\App\Http\Controllers\TaskCategoryPageController::class, 'create'])->name('categories.create');
        Route::post('categories', [\App\Http\Controllers\TaskCategoryPageController::class, 'store'])->name('categories.store');
        Route::get('categories/{category}/edit', [\App\Http\Controllers\TaskCategoryPageController::class, 'edit'])->name('categories.edit');
        Route::patch('categories/{category}', [\App\Http\Controllers\TaskCategoryPageController::class, 'update'])->name('categories.update');
        Route::delete('categories/{category}', [\App\Http\Controllers\TaskCategoryPageController::class, 'destroy'])->name('categories.destroy');
        Route::post('categories/reorder', [\App\Http\Controllers\TaskCategoryPageController::class, 'reorder'])->name('categories.reorder');
    });
    // Use controller for show so we can pass the post as an Inertia prop
    Route::get('/posts/{post}', [PostController::class, 'showPage'])->name('posts.show');
    Route::get('/posts/{post}/edit', [PostController::class, 'editPage'])->name('posts.edit');

    // 在庫管理（Inertia pages）
    Route::get('/inventory', [\App\Http\Controllers\InventoryPageController::class, 'index'])->name('inventory.index');
    Route::get('/inventory/create', [\App\Http\Controllers\InventoryPageController::class, 'create'])->name('inventory.create');
    Route::post('/inventory/import-csv', [\App\Http\Controllers\InventoryPageController::class, 'importCsv'])->name('inventory.import_csv');
    Route::get('/inventory/export-csv', [\App\Http\Controllers\InventoryPageController::class, 'exportCsv'])->name('inventory.export_csv');
    // 物件管理（入退寮ガント表示）
    Route::get('/properties', [\App\Http\Controllers\PropertyPageController::class, 'index'])->name('properties.index');
    // 物件マスタ管理トップ
    Route::get('/properties/admin', [\App\Http\Controllers\PropertyAdminController::class, 'index'])->name('properties.admin');
    // explicit named route for masters properties index (Ziggy-safe)
    Route::get('/properties/masters/properties', [\App\Http\Controllers\PropertyAdminController::class, 'index'])->name('properties.masters.properties.index');
    // マスタ: 物件 / 不動産会社 / 家具
    Route::prefix('properties')->name('properties.')->group(function () {
        Route::resource('masters/real-estate-agents', \App\Http\Controllers\RealEstateAgentController::class)->only(['index', 'create', 'store', 'edit', 'update', 'destroy']);
        Route::resource('masters/furniture-masters', \App\Http\Controllers\FurnitureMasterController::class)->only(['index', 'create', 'store', 'edit', 'update', 'destroy']);
        Route::resource('masters/properties', \App\Http\Controllers\PropertyAdminController::class)->only(['index', 'create', 'store', 'edit', 'update', 'destroy']);
        // reorder endpoints for drag-and-drop ordering
        Route::post('masters/real-estate-agents/reorder', [\App\Http\Controllers\RealEstateAgentController::class, 'reorder'])->name('properties.masters.real-estate-agents.reorder');
        Route::post('masters/furniture-masters/reorder', [\App\Http\Controllers\FurnitureMasterController::class, 'reorder'])->name('properties.masters.furniture-masters.reorder');
        Route::post('masters/properties/reorder', [\App\Http\Controllers\PropertyAdminController::class, 'reorder'])->name('properties.masters.properties.reorder');

        // Accept POST for update to support clients that send POST instead of PATCH
        Route::post('masters/real-estate-agents/{real_estate_agent}', [\App\Http\Controllers\RealEstateAgentController::class, 'update'])->name('properties.masters.real-estate-agents.update.post');
        Route::post('masters/furniture-masters/{furniture_master}', [\App\Http\Controllers\FurnitureMasterController::class, 'update'])->name('properties.masters.furniture-masters.update.post');
        Route::post('masters/properties/{property}', [\App\Http\Controllers\PropertyAdminController::class, 'update'])->name('properties.masters.properties.update.post');
        // property furniture (物件の家具) create endpoint used by the admin UI when editing a property
        Route::post('masters/property-furniture', [\App\Http\Controllers\PropertyFurnitureController::class, 'store'])->name('properties.masters.property-furniture.store');
        // update existing property furniture row (POST to support clients that post)
        Route::post('masters/property-furniture/{property_furniture}', [\App\Http\Controllers\PropertyFurnitureController::class, 'update'])->name('properties.masters.property-furniture.update.post');
        // delete property furniture row
        Route::delete('masters/property-furniture/{property_furniture}', [\App\Http\Controllers\PropertyFurnitureController::class, 'destroy'])->name('properties.masters.property-furniture.destroy');
    });
    // 在庫カテゴリ管理 (一覧・作成・更新・削除) — 名前空間を inventory.* に揃える
    Route::prefix('inventory')->name('inventory.')->group(function () {
        Route::resource('categories', \App\Http\Controllers\InventoryCategoryController::class)->except(['show']);
        // reorder categories by drag-and-drop (expects { order: [id,...] })
        Route::post('categories/reorder', [\App\Http\Controllers\InventoryCategoryController::class, 'reorder'])->name('categories.reorder');
        // Damage conditions administration (破損状態)
        Route::resource('damage-conditions', \App\Http\Controllers\DamageConditionController::class)->except(['show']);
        // reorder damage conditions
        Route::post('damage-conditions/reorder', [\App\Http\Controllers\DamageConditionController::class, 'reorder'])->name('damage-conditions.reorder');
        // inventory stock logs (change history)
        Route::get('stock-logs', [\App\Http\Controllers\InventoryStockLogController::class, 'index'])->name('stock_logs.index');
        // damaged inventory page
        Route::inertia('damaged', 'inventory/damaged/index')->name('damaged');
    });

    // --- 管理: 休日登録 ---
    Route::inertia('/admin/holidays', 'admin/holidays')->name('admin.holidays');

    // Activity log admin page
    Route::get('/admin/activity-logs', [App\Http\Controllers\Admin\ActivityLogController::class, 'index'])->name('admin.activity-logs');

    // シフト変更履歴
    Route::get('/admin/shift-change-logs', [App\Http\Controllers\Admin\ShiftChangeLogController::class, 'index'])->name('admin.shift-change-logs');
    Route::patch('/admin/shift-change-logs/{shiftChangeLog}/memo', [App\Http\Controllers\Admin\ShiftChangeLogController::class, 'updateMemo'])->name('admin.shift-change-logs.memo');

    // 日報ページ（Inertia）
    Route::get('/daily-reports', [App\Http\Controllers\DailyReportController::class, 'indexPage'])->name('daily_reports.index');
    // 日次ノート（Inertia） — 1日1シートの共有ノート
    Route::inertia('/daily-notes', 'daily-notes/index')->name('daily_notes.index');
});

require __DIR__ . '/auth.php';
