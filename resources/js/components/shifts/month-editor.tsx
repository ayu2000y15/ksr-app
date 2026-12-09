import { Button } from '@/components/ui/button';
import Toast from '@/components/ui/toast';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { Link, router } from '@inertiajs/react';
import axios from 'axios';
import { ArrowLeft, ArrowRight, Car, ChevronLeft, ChevronRight, Info } from 'lucide-react';
import { memo, useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';

type Cell = '' | 'day' | 'night' | 'leave';

// 固定休希望の曜日コード→日本語ラベル
const WEEKDAY_LABEL_MAP: Record<string, string> = {
    Mon: '月', Tue: '火', Wed: '水', Thu: '木', Fri: '金', Sat: '土', Sun: '日',
    '0': '日', '1': '月', '2': '火', '3': '水', '4': '木', '5': '金', '6': '土',
};

// 表示順: 月→日
const WEEKDAY_ORDER = ['月', '火', '水', '木', '金', '土', '日'];

// preferred_week_days（配列 / JSON文字列 / 二重エンコード文字列）を日本語ラベルの文字列へ
const formatPreferredDays = (raw: unknown): string => {
    let arr: unknown[] = [];
    if (Array.isArray(raw)) {
        arr = raw;
    } else if (typeof raw === 'string' && raw.trim() !== '') {
        try {
            let parsed: unknown = JSON.parse(raw);
            if (typeof parsed === 'string') parsed = JSON.parse(parsed); // 二重エンコード対策
            arr = Array.isArray(parsed) ? parsed : [];
        } catch {
            arr = [];
        }
    }
    const labels = arr.map((d) => WEEKDAY_LABEL_MAP[String(d)] ?? String(d)).filter((s) => s !== '');
    // 月→日の順に並べ替え（未知のラベルは末尾）
    labels.sort((a, b) => {
        const ia = WEEKDAY_ORDER.indexOf(a);
        const ib = WEEKDAY_ORDER.indexOf(b);
        return (ia === -1 ? 99 : ia) - (ib === -1 ? 99 : ib);
    });
    return labels.length ? labels.join('・') : 'なし';
};

// 基本出勤時間の表示（00:00〜00:00 や未設定は「デフォルト設定」）
const formatTimeRange = (start?: string | null, end?: string | null): string => {
    const norm = (t?: string | null) => (t ? String(t).slice(0, 5) : '');
    const s = norm(start);
    const e = norm(end);
    if ((!s || s === '00:00') && (!e || e === '00:00')) return 'デフォルト設定';
    return `${s || '—'} 〜 ${e || '—'}`;
};

// ユーザー名ホバー時に表示する詳細ツールチップの中身
const UserDetailTooltipBody = ({ user }: { user: Record<string, unknown> }) => {
    const condition = user.employment_condition;
    const conditionLabel = condition === 'dormitory' ? '寮' : condition === 'commute' ? '通勤' : '—';
    const countRaw = user.preferred_week_days_count;
    const rows: Array<{ label: string; value: ReactNode }> = [
        { label: '採用条件', value: conditionLabel },
        { label: '基本出勤時間', value: formatTimeRange(user.default_start_time as string, user.default_end_time as string) },
        { label: '週休希望日数', value: countRaw !== null && countRaw !== undefined && countRaw !== '' ? `${countRaw}日` : '—' },
        { label: '固定休希望', value: formatPreferredDays(user.preferred_week_days) },
        { label: '勤務備考', value: (user.employment_notes as string) || '—' },
        { label: 'メモ', value: (user.memo as string) || '—' },
    ];
    return (
        <div className="space-y-1">
            <div className="mb-1 border-b border-white/20 pb-1 text-xs font-semibold">{String(user.name ?? '')}</div>
            {rows.map((r) => (
                <div key={r.label} className="flex gap-2 text-[11px] leading-snug">
                    <span className="w-20 flex-shrink-0 text-white/70">{r.label}</span>
                    <span className="whitespace-pre-wrap break-words">{r.value}</span>
                </div>
            ))}
        </div>
    );
};

// 日付文字列(YYYY-MM-DD)をローカルタイムのDateに変換（new Date('YYYY-MM-DD') のUTC解釈を避ける）
const isoToLocalDate = (iso: string): Date => {
    const parts = (iso || '').split('-').map((p) => parseInt(p, 10));
    if (parts.length < 3 || parts.some((n) => Number.isNaN(n))) return new Date(iso);
    return new Date(parts[0], parts[1] - 1, parts[2]);
};

const pad2 = (n: number) => String(n).padStart(2, '0');

// 1日分の事前計算メタ情報（セル描画時の再計算を無くすため visibleDays 変化時に一括計算する）
type DayMeta = {
    ts: number; // その日 0:00 のローカルtimestamp
    weekday: number;
    isSat: boolean;
    isSun: boolean;
    isHoliday: boolean;
    isPast: boolean;
    dayBgClass: string;
    hasDay: boolean;
    hasNight: boolean;
};

// 月別（16日〜翌15日）出勤日数を1ユーザー分のgridから計算する純粋関数
const computeMonthlyCounts = (
    rowValues: Record<string, Cell> | undefined,
    currentYear: number,
    currentMonth: number,
): Array<{ label: string; count: number }> => {
    const source = rowValues ?? {};
    const counts: Array<{ label: string; count: number }> = [];
    for (let i = 0; i < 4; i++) {
        let y = currentYear;
        let m = currentMonth + i;
        while (m > 11) {
            y += 1;
            m -= 12;
        }
        let prevY = y;
        let prevM = m - 1;
        if (prevM < 0) {
            prevY -= 1;
            prevM = 11;
        }
        const startDate = `${prevY}-${pad2(prevM + 1)}-16`;
        const endDate = `${y}-${pad2(m + 1)}-15`;
        let count = 0;
        for (const date in source) {
            const val = source[date];
            if (date >= startDate && date <= endDate && (val === 'day' || val === 'night')) count++;
        }
        counts.push({ label: `${m + 1}月`, count });
    }
    return counts;
};

// 1ユーザー分のシフトセル行。React.memoで「編集された行だけ」再描画されるようにする。
const UserShiftRow = memo(function UserShiftRow({
    user,
    visibleDays,
    dayMeta,
    rowValues,
    onChange,
}: {
    user: { id: number; employment_start_date?: string | null; employment_end_date?: string | null; [k: string]: unknown };
    visibleDays: string[];
    dayMeta: Record<string, DayMeta>;
    rowValues: Record<string, Cell> | undefined;
    onChange: (userId: number, date: string, val: Cell) => void;
}) {
    const empStartTs = useMemo(() => {
        if (!user.employment_start_date) return null;
        const d = isoToLocalDate(user.employment_start_date);
        d.setHours(0, 0, 0, 0);
        return d.getTime();
    }, [user.employment_start_date]);
    const empEndTs = useMemo(() => {
        if (!user.employment_end_date) return null;
        const d = isoToLocalDate(user.employment_end_date);
        d.setHours(0, 0, 0, 0);
        return d.getTime();
    }, [user.employment_end_date]);

    return (
        <div className="flex h-20 border-b" style={{ minHeight: '3rem' }}>
            {visibleDays.map((d) => {
                const meta = dayMeta[d];
                const cellVal = (rowValues?.[d] ?? '') as Cell;
                const cellBgClass =
                    cellVal === 'day'
                        ? 'bg-yellow-100 text-yellow-800'
                        : cellVal === 'night'
                          ? 'bg-blue-100 text-blue-800'
                          : cellVal === 'leave'
                            ? 'bg-red-100 text-red-800'
                            : '';
                const inEmploymentPeriod =
                    (empStartTs !== null || empEndTs !== null) &&
                    (empStartTs === null || (meta && meta.ts >= empStartTs)) &&
                    (empEndTs === null || (meta && meta.ts <= empEndTs));
                const employmentBgClass = inEmploymentPeriod ? 'bg-orange-100' : '';
                const isPast = meta ? meta.isPast : false;
                return (
                    <div
                        key={d}
                        className={`flex w-12 flex-shrink-0 items-center justify-center border-r p-1 text-center ${employmentBgClass || (meta ? meta.dayBgClass : '')}`}
                    >
                        <select
                            value={cellVal}
                            onChange={(e) => onChange(user.id, d, e.target.value as Cell)}
                            className={`w-full rounded border py-1 text-xs ${cellBgClass} ${isPast ? 'cursor-not-allowed opacity-60' : ''}`}
                            disabled={isPast}
                            title={isPast ? '過去日は変更できません。\n時間を変更する場合は日間タイムラインから変更してください。' : ''}
                        >
                            <option value=""> </option>
                            {((meta && meta.hasDay) || cellVal === 'day') && <option value="day">昼</option>}
                            {((meta && meta.hasNight) || cellVal === 'night') && <option value="night">夜</option>}
                            <option value="leave">休</option>
                        </select>
                    </div>
                );
            })}
        </div>
    );
});

export default function MonthEditor({
    users,
    days,
    holidays = [],
    existingShifts = {},
    shiftDetails = [],
    // optional map provided by server: userId -> 出勤日数
    attendanceCounts,
    // optional array of default shift patterns from server
    defaultShifts,
    // optional array of published dates
    publishedDates = [],
    onMonthChange,
    accentClass,
}: {
    users: Array<{ id: number; name: string; position?: number; season_no?: number | null; [k: string]: any }>;
    days: string[];
    holidays?: string[];
    existingShifts?: Record<number, Record<string, Cell>>;
    shiftDetails?: any[];
    attendanceCounts?: Record<number, number>;
    defaultShifts?: Array<any>;
    publishedDates?: string[];
    onMonthChange?: (monthIso: string) => void;
    accentClass?: string;
}) {
    // parse YYYY-MM-DD into a local Date (avoid new Date('YYYY-MM-DD') which is parsed as UTC in many engines)
    const parseLocal = (iso?: string) => {
        if (!iso) return new Date();
        const parts = iso.split('-').map((p) => parseInt(p, 10));
        if (parts.length < 3 || parts.some((n) => Number.isNaN(n))) return new Date(iso);
        return new Date(parts[0], parts[1] - 1, parts[2]);
    };

    // small pad helper used for building month query
    const pad = (n: number) => String(n).padStart(2, '0');

    // client-side sorted users: prefer position then id (stable fallback by name)
    const sortedUsers = useMemo(() => {
        try {
            const list = Array.isArray(users) ? users.slice() : [];
            return list.sort((a: any, b: any) => {
                const ak = Number(a.position ?? a.id ?? 0);
                const bk = Number(b.position ?? b.id ?? 0);
                if (ak !== bk) return ak - bk;
                // fallback: keep deterministic order by id then name
                const aid = Number(a.id ?? 0);
                const bid = Number(b.id ?? 0);
                if (aid !== bid) return aid - bid;
                return String(a.name ?? '').localeCompare(String(b.name ?? ''));
            });
        } catch {
            return users || [];
        }
    }, [users]);

    // month state so arrows can navigate months (initialized from `days` prop)
    const [currentYear, setCurrentYear] = useState(() => {
        if (days && days.length) return parseLocal(days[0]).getFullYear();
        return new Date().getFullYear();
    });
    const [currentMonth, setCurrentMonth] = useState(() => {
        if (days && days.length) return parseLocal(days[0]).getMonth();
        return new Date().getMonth();
    });

    // keep internal month state in sync when parent-provided `days` changes
    useEffect(() => {
        if (days && days.length) {
            const d = parseLocal(days[0]);
            setCurrentYear(d.getFullYear());
            setCurrentMonth(d.getMonth());
        }
    }, [days]);

    // compute visible days as continuous 4 payroll periods:
    // from previous month's 16th to current+3 month's 15th
    const visibleDays = useMemo(() => {
        const pad = (n: number) => String(n).padStart(2, '0');
        const out: string[] = [];

        let startY = currentYear;
        let startM = currentMonth - 1;
        if (startM < 0) {
            startY -= 1;
            startM = 11;
        }
        const start = new Date(startY, startM, 16);

        let endY = currentYear;
        let endM = currentMonth + 3;
        while (endM > 11) {
            endY += 1;
            endM -= 12;
        }
        const end = new Date(endY, endM, 15);

        for (let dt = new Date(start); dt <= end; dt.setDate(dt.getDate() + 1)) {
            out.push(`${dt.getFullYear()}-${pad(dt.getMonth() + 1)}-${pad(dt.getDate())}`);
        }

        return out;
    }, [currentYear, currentMonth]);

    // 日付ごとのメタ情報を事前計算（セル描画のたびに parseLocal / holidays.includes / defaultShifts.some を
    // 繰り返さないようにする）。visibleDays・holidays・defaultShifts が変わったときだけ再計算。
    const dayMeta = useMemo(() => {
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const todayTime = today.getTime();
        const holidaySet = new Set(holidays || []);
        const ds = defaultShifts || [];
        const map: Record<string, DayMeta> = {};
        for (const d of visibleDays) {
            const dt = isoToLocalDate(d);
            const wd = dt.getDay();
            const isSat = wd === 6;
            const isSun = wd === 0;
            const isHoliday = holidaySet.has(d);
            const ts = new Date(dt.getFullYear(), dt.getMonth(), dt.getDate()).getTime();
            const isPast = ts < todayTime;
            const dayBgClass = isHoliday || isSun ? 'bg-red-50' : isSat ? 'bg-blue-50' : '';
            const patternType = isHoliday ? 'holiday' : 'weekday';
            const hasDay = ds.some(
                (p: any) => Number(p.day_of_week) === wd && String(p.shift_type) === 'day' && String(p.type) === patternType,
            );
            const hasNight = ds.some(
                (p: any) => Number(p.day_of_week) === wd && String(p.shift_type) === 'night' && String(p.type) === patternType,
            );
            map[d] = { ts, weekday: wd, isSat, isSun, isHoliday, isPast, dayBgClass, hasDay, hasNight };
        }
        return map;
    }, [visibleDays, holidays, defaultShifts]);

    // 去年の同月同日 (YYYY-MM-DD)
    const lastYearOf = useCallback((iso: string) => {
        const [y, m, d] = iso.split('-');
        return `${Number(y) - 1}-${m}-${d}`;
    }, []);

    // 去年の日別 昼/夜 出勤人数（出勤数フッターの参考値）
    const [lastYearCounts, setLastYearCounts] = useState<Record<string, { day: number; night: number }>>({});
    useEffect(() => {
        if (!visibleDays.length) return;
        let cancelled = false;
        const from = lastYearOf(visibleDays[0]);
        const to = lastYearOf(visibleDays[visibleDays.length - 1]);
        axios
            .get('/shifts/attendance-counts', { params: { from, to } })
            .then((res) => {
                if (!cancelled) setLastYearCounts((res.data && res.data.counts) || {});
            })
            .catch(() => {
                if (!cancelled) setLastYearCounts({});
            });
        return () => {
            cancelled = true;
        };
    }, [visibleDays, lastYearOf]);

    // state grid: userId -> date -> value
    const buildInitialGrid = useCallback(
        (dayList: string[]) => {
            const initial: Record<number, Record<string, Cell>> = {};
            const es = existingShifts as Record<string, Record<string, Cell>> | undefined;
            (sortedUsers || []).forEach((u: any) => {
                initial[u.id] = {};
                dayList.forEach((d) => {
                    // prefer existing DB value (handle numeric or string keys), otherwise empty (未設定)
                    let val: Cell = '';
                    const source = es?.[String(u.id)] ?? es?.[u.id];
                    if (source && source[d] !== undefined) {
                        val = source[d] as Cell;
                    }
                    initial[u.id][d] = val;
                });
            });
            return initial;
        },
        [sortedUsers, existingShifts],
    );

    const [grid, setGrid] = useState<Record<number, Record<string, Cell>>>(() => ({}));
    // keep a ref to grid so async callbacks can read latest values
    const gridRef = useRef(grid);
    useEffect(() => {
        gridRef.current = grid;
    }, [grid]);
    const [saving, setSaving] = useState(false);
    // 一括処理中は画面全体をブロックしてローディング表示する
    const [bulkProcessing, setBulkProcessing] = useState(false);
    const [toast, setToast] = useState<{ message: string; type?: 'success' | 'error' | 'info' } | null>(null);

    const [selectedDates, setSelectedDates] = useState<Set<string>>(() => new Set());
    const [selectedUsers, setSelectedUsers] = useState<Set<number>>(() => new Set());

    // 一括処理（自動登録 / 空欄）の結果モーダル
    type BulkResultRow = { user_id: number; user_name: string; date: string; weekday?: string; detail?: string };
    type BulkErrorRow = { user_id: number; user_name: string; date: string; message: string };
    type BulkResult = {
        title: string;
        message: string;
        summary: Record<string, number>;
        results: BulkResultRow[];
        skipped: Record<string, number>;
        errors: BulkErrorRow[];
    } | null;
    const [bulkResult, setBulkResult] = useState<BulkResult>(null);

    const closeBulkResult = () => {
        setBulkResult(null);
        // 結果を閉じたタイミングで最新状態を反映
        const monthParam = `${currentYear}-${pad(currentMonth + 1)}-01`;
        router.get(route('shifts.index', { month: monthParam }), {}, { preserveState: false, preserveScroll: false });
    };

    // published dates state
    const [publishedDatesState, setPublishedDatesState] = useState<Set<string>>(() => new Set(publishedDates || []));

    // sync publishedDatesState when prop changes
    useEffect(() => {
        setPublishedDatesState(new Set(publishedDates || []));
    }, [publishedDates]);

    // attendance map shown in UI; initialized from prop if provided
    const [attendanceMap, setAttendanceMap] = useState<Record<number, number>>(() =>
        typeof attendanceCounts !== 'undefined' && attendanceCounts ? { ...attendanceCounts } : {},
    );

    // when prop changes, sync
    useEffect(() => {
        if (typeof attendanceCounts !== 'undefined' && attendanceCounts) {
            setAttendanceMap({ ...attendanceCounts });
        }
    }, [attendanceCounts]);

    // debounce map to coalesce rapid changes
    const pendingSavesRef = useRef<Record<string, NodeJS.Timeout>>({});

    // build grid when visibleDays, users or existingShifts change
    useEffect(() => {
        setGrid(buildInitialGrid(visibleDays));
    }, [visibleDays, users, existingShifts, buildInitialGrid]);

    const setCell = (userId: number, date: string, val: Cell) => {
        setGrid((prev) => ({ ...prev, [userId]: { ...prev[userId], [date]: val } }));
    };

    // セル変更ハンドラ: 参照を安定させてメモ化した行が無駄に再描画されないようにする（最新ロジックはrefで参照）
    const cellChangeRef = useRef<(userId: number, date: string, val: Cell) => void>(() => {});
    cellChangeRef.current = (userId: number, date: string, val: Cell) => {
        setCell(userId, date, val);
        queueSave(userId, date, val);
    };
    const handleCellChange = useCallback((userId: number, date: string, val: Cell) => {
        cellChangeRef.current(userId, date, val);
    }, []);

    // helper to get attendance count for a user: prefer server-provided map, then user fields, otherwise count from existingShifts for visibleDays
    const getAttendanceCount = (u: { id: number; [k: string]: unknown }) => {
        if (attendanceMap && attendanceMap[u.id] !== undefined) return attendanceMap[u.id];
        if (u.attendance_count !== undefined) return u.attendance_count;
        if (u.work_days !== undefined) return u.work_days;

        const es = existingShifts as Record<string, Record<string, Cell>> | undefined;
        const source = es?.[String(u.id)] ?? es?.[u.id];
        if (!source) return 0;
        return visibleDays.reduce((acc, d) => acc + (source[d] === 'day' || source[d] === 'night' ? 1 : 0), 0);
    };

    // Calculate monthly attendance counts (16th to 15th) for each of the 4 months
    const getMonthlyAttendanceCounts = (u: { id: number; [k: string]: unknown }) => {
        // Prefer current grid so counts reflect the visible 16th-15th periods and in-page edits.
        const source = grid[u.id] ?? {};
        if (!source) return [];

        const counts: Array<{ label: string; count: number }> = [];

        // Generate 4 periods starting from previous month's 16th
        for (let i = 0; i < 4; i++) {
            let y = currentYear;
            let m = currentMonth + i;
            while (m > 11) {
                y += 1;
                m -= 12;
            }

            // Period is from 16th of previous month to 15th of current month
            let prevY = y;
            let prevM = m - 1;
            if (prevM < 0) {
                prevY -= 1;
                prevM = 11;
            }

            const startDate = `${prevY}-${pad(prevM + 1)}-16`;
            const endDate = `${y}-${pad(m + 1)}-15`;

            let count = 0;
            for (const [date, val] of Object.entries(source)) {
                if (date >= startDate && date <= endDate && (val === 'day' || val === 'night')) {
                    count++;
                }
            }

            counts.push({
                label: `${m + 1}月`,
                count,
            });
        }

        return counts;
    };

    // フッターの日別 昼/夜 合計を1パスで事前集計（描画中に Object.keys(grid) を日数×2回走査しない）
    const footerCounts = useMemo(() => {
        const day: Record<string, number> = {};
        const night: Record<string, number> = {};
        for (const d of visibleDays) {
            day[d] = 0;
            night[d] = 0;
        }
        for (const uid in grid) {
            const row = grid[uid];
            if (!row) continue;
            for (const d of visibleDays) {
                const v = row[d];
                if (v === 'day') day[d] += 1;
                else if (v === 'night') night[d] += 1;
            }
        }
        return { day, night };
    }, [grid, visibleDays]);

    const scrolledToTodayRef = useRef(false);
    // ref to store ongoing animation frames so we can cancel them
    const scrollAnimRef = useRef<Record<string, number | null>>({});

    // animate scrollLeft to target over duration (ms) with easeInOutQuad
    const animateScroll = (el: HTMLElement, target: number, duration = 360, key = 'default') => {
        if (!el) return;
        // cancel previous
        const prev = scrollAnimRef.current[key];
        if (prev) cancelAnimationFrame(prev);
        const start = el.scrollLeft;
        const delta = target - start;
        if (delta === 0) return;
        const startTime = performance.now();

        const ease = (t: number) => (t < 0.5 ? 2 * t * t : -1 + (4 - 2 * t) * t); // easeInOut

        const step = (now: number) => {
            const elapsed = now - startTime;
            const t = Math.min(1, elapsed / duration);
            const eased = ease(t);
            el.scrollLeft = Math.round(start + delta * eased);
            if (t < 1) {
                scrollAnimRef.current[key] = requestAnimationFrame(step);
            } else {
                scrollAnimRef.current[key] = null;
                // ensure final position
                el.scrollLeft = target;
            }
        };

        scrollAnimRef.current[key] = requestAnimationFrame(step);
    };
    const handleScrollInteraction = (delta: number) => {
        console.debug('[MonthEditor] handleScrollInteraction', { delta });
        scrollBy(delta);
    };

    // scroll by a fraction of the visible viewport (direction: -1 left, 1 right)
    const scrollViewport = (direction: number) => {
        const cal = document.getElementById('calendar-scroll-container') as HTMLElement | null;
        if (!cal) {
            // fallback to fixed amount
            handleScrollInteraction(direction * 48 * 7);
            return;
        }
        // scroll by 90% of the visible width to behave like normal horizontal paging
        const delta = Math.round(cal.clientWidth * 0.9) * direction;
        handleScrollInteraction(delta);
    };

    const scrollBy = (delta: number) => {
        // デバッグ付き: メインカレンダーエリアの横スクロール（scrollTo を使い、範囲チェックを行う）
        const calendarScrollContainer = document.getElementById('calendar-scroll-container') as HTMLElement | null;
        console.debug('[MonthEditor] scrollBy called', { delta, calendarScrollContainerExists: !!calendarScrollContainer });
        if (calendarScrollContainer) {
            const scrollLeft = calendarScrollContainer.scrollLeft;
            const scrollWidth = calendarScrollContainer.scrollWidth;
            const clientWidth = calendarScrollContainer.clientWidth;
            const maxLeft = Math.max(0, scrollWidth - clientWidth);
            const target = Math.min(maxLeft, Math.max(0, scrollLeft + delta));
            const metrics = { scrollLeft, scrollWidth, clientWidth, maxLeft, target };
            console.debug('[MonthEditor] calendar metrics', metrics);
            try {
                animateScroll(calendarScrollContainer, target, 360, 'calendar');
            } catch (e) {
                // フォールバック
                console.debug('[MonthEditor] animateScroll failed, falling back to assignment', e);
                calendarScrollContainer.scrollLeft = target;
            }
            // ログのために少し遅延して最終位置を出す
            setTimeout(() => console.debug('[MonthEditor] calendar final scrollLeft', calendarScrollContainer.scrollLeft), 50);
        }

        // 統計フッターの横スクロールも連動
        const footerScrollContainer = document.getElementById('footer-scroll-container') as HTMLElement | null;
        console.debug('[MonthEditor] footer exists', { footerScrollContainerExists: !!footerScrollContainer });
        if (footerScrollContainer) {
            const scrollLeftF = footerScrollContainer.scrollLeft;
            const scrollWidthF = footerScrollContainer.scrollWidth;
            const clientWidthF = footerScrollContainer.clientWidth;
            const maxLeftF = Math.max(0, scrollWidthF - clientWidthF);
            const targetF = Math.min(maxLeftF, Math.max(0, scrollLeftF + delta));
            const metricsF = { scrollLeftF, scrollWidthF, clientWidthF, maxLeftF, targetF };
            console.debug('[MonthEditor] footer metrics', metricsF);
            try {
                animateScroll(footerScrollContainer, targetF, 360, 'footer');
            } catch (e) {
                console.debug('[MonthEditor] footer animateScroll failed, falling back', e);
                footerScrollContainer.scrollLeft = targetF;
            }
            setTimeout(() => console.debug('[MonthEditor] footer final scrollLeft', footerScrollContainer.scrollLeft), 50);
        }
    };

    // on first render (or when visibleDays changes), auto-scroll so today is visible in the viewport
    useEffect(() => {
        try {
            if (scrolledToTodayRef.current) return;

            // build today's yyyy-mm-dd key in local timezone
            const now = new Date();
            const pad = (n: number) => String(n).padStart(2, '0');
            const key = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
            if (!visibleDays.includes(key)) return;

            const calendarScrollContainer = document.getElementById('calendar-scroll-container');
            if (!calendarScrollContainer) return;

            // find the header cell for today
            const th = calendarScrollContainer.querySelector(`div[data-date="${key}"]`) as HTMLElement | null;
            if (!th) return;

            // center the column in the visible area when possible
            const targetLeft = Math.max(0, th.offsetLeft - calendarScrollContainer.clientWidth / 2 + th.clientWidth / 2);
            calendarScrollContainer.scrollTo({ left: targetLeft, behavior: 'auto' });

            // 統計フッターも同期
            const footerScrollContainer = document.getElementById('footer-scroll-container');
            if (footerScrollContainer) {
                footerScrollContainer.scrollTo({ left: targetLeft, behavior: 'auto' });
            }

            scrolledToTodayRef.current = true;
        } catch {
            // noop on errors
        }
    }, [visibleDays]);

    const handlePrev = () => {
        let ty = currentYear;
        let tm = currentMonth - 4;
        // handle year underflow
        while (tm < 0) {
            ty -= 1;
            tm += 12;
        }
        const monthParam = `${ty}-${pad(tm + 1)}-01`;
        if (onMonthChange) return onMonthChange(monthParam);
        router.get(route('shifts.index', { month: monthParam }), {}, { preserveState: true, preserveScroll: true });
    };

    const handleNext = () => {
        let ty = currentYear;
        let tm = currentMonth + 4;
        // handle year overflow
        while (tm > 11) {
            ty += 1;
            tm -= 12;
        }
        const monthParam = `${ty}-${pad(tm + 1)}-01`;
        if (onMonthChange) return onMonthChange(monthParam);
        router.get(route('shifts.index', { month: monthParam }), {}, { preserveState: true, preserveScroll: true });
    };

    const saveEntry = async (userId: number, date: string, shift_type: Cell) => {
        setSaving(true);
        try {
            // treat empty string as null -> server will delete existing shift
            const payloadType = shift_type === '' ? null : shift_type;
            const res = await axios.post(route('shifts.bulk_update'), { entries: [{ user_id: userId, date, shift_type: payloadType }] });
            const msg = res?.data?.message ?? '保存しました';
            setToast({ message: msg, type: 'success' });
            // after successful save, recalc attendance count for this user from gridRef
            try {
                const g = gridRef.current[userId] ?? {};
                const cnt = visibleDays.reduce((acc, d) => {
                    const v = g[d] ?? '';
                    return acc + (v === 'day' || v === 'night' ? 1 : 0);
                }, 0);
                setAttendanceMap((prev) => ({ ...(prev ?? {}), [userId]: cnt }));
            } catch {
                // ignore
            }
        } catch (err: unknown) {
            // try to extract a meaningful message safely
            let msg = '保存に失敗しました';
            try {
                const j = err as { response?: { data?: { message?: string } } };
                if (j?.response?.data?.message) msg = j.response.data.message;
            } catch {
                // ignore extraction errors
            }
            setToast({ message: msg, type: 'error' });
        } finally {
            setSaving(false);
        }
    };

    const queueSave = (userId: number, date: string, shift_type: Cell) => {
        const key = `${userId}:${date}`;
        if (pendingSavesRef.current[key]) clearTimeout(pendingSavesRef.current[key]);
        // debounce 300ms
        pendingSavesRef.current[key] = setTimeout(() => {
            delete pendingSavesRef.current[key];
            saveEntry(userId, date, shift_type);
        }, 300) as unknown as NodeJS.Timeout;
    };

    const weekdayShort = (iso: string) => {
        const dt = parseLocal(iso);
        return ['日', '月', '火', '水', '木', '金', '土'][dt.getDay()];
    };

    // determine whether a default shift pattern exists for the given date and shift_type
    const hasDefaultFor = (date: string, shiftType: 'day' | 'night') => {
        try {
            const dt = parseLocal(date);
            const dow = dt.getDay(); // 0-6
            const isHoliday = (holidays || []).includes(date);
            const patternType = isHoliday ? 'holiday' : 'weekday';
            const ds = defaultShifts || [];
            return ds.some((p: any) => {
                // be lenient about numeric/string types
                const pDow = Number(p.day_of_week);
                const pShift = p.shift_type;
                const pType = p.type;
                return pDow === dow && String(pShift) === shiftType && String(pType) === patternType;
            });
        } catch {
            return false;
        }
    };

    // determine whether there exists any 'work' ShiftDetail that overlaps the given date
    const hasWorkForDate = (date: string) => {
        try {
            if (!shiftDetails || !Array.isArray(shiftDetails)) return false;
            const dayStart = new Date(date + 'T00:00:00');
            const dayEnd = new Date(date + 'T23:59:59');
            const parseOrNull = (v: any) => {
                if (!v) return null;
                const s = String(v).replace(' ', 'T');
                const d = new Date(s);
                return isNaN(d.getTime()) ? null : d;
            };
            return (shiftDetails || []).some((sd: any) => {
                try {
                    if (sd.type !== 'work') return false;
                    const s = parseOrNull(sd.start_time ?? sd.date);
                    const e = parseOrNull(sd.end_time ?? sd.start_time ?? sd.date);
                    if (!s || !e) return false;
                    return s <= dayEnd && e >= dayStart;
                } catch {
                    return false;
                }
            });
        } catch {
            return false;
        }
    };

    // determine whether a date is inside user's employment period (inclusive)
    const isWithinEmploymentPeriod = (u: { [k: string]: unknown }, date: string) => {
        try {
            const target = parseLocal(date);
            target.setHours(0, 0, 0, 0);

            const startRaw = u.employment_start_date as string | undefined;
            const endRaw = u.employment_end_date as string | undefined;

            const start = startRaw ? parseLocal(startRaw) : null;
            const end = endRaw ? parseLocal(endRaw) : null;

            if (start) start.setHours(0, 0, 0, 0);
            if (end) end.setHours(0, 0, 0, 0);

            if (start && target < start) return false;
            if (end && target > end) return false;
            // if either bound exists and checks passed, treat as in-period
            return !!(start || end);
        } catch {
            return false;
        }
    };

    const toggleDateSelection = (date: string) => {
        try {
            const dt = parseLocal(date);
            const dayStart = new Date(dt.getFullYear(), dt.getMonth(), dt.getDate()).getTime();
            const today = new Date();
            today.setHours(0, 0, 0, 0);
            if (dayStart < today.getTime()) return; // ignore past dates
        } catch {
            // if parse fails, proceed with toggle
        }

        setSelectedDates((prev) => {
            const next = new Set(prev);
            if (next.has(date)) next.delete(date);
            else next.add(date);
            return next;
        });
    };

    const toggleUserSelection = (userId: number) => {
        setSelectedUsers((prev) => {
            const next = new Set(prev);
            if (next.has(userId)) next.delete(userId);
            else next.add(userId);
            return next;
        });
    };

    const toggleAllUsers = () => {
        if (selectedUsers.size === sortedUsers.length) {
            setSelectedUsers(new Set());
        } else {
            setSelectedUsers(new Set(sortedUsers.map((u: any) => u.id)));
        }
    };

    const toggleAllDates = () => {
        // only toggle future dates
        const futureDates = visibleDays.filter((d) => {
            try {
                const dt = parseLocal(d);
                const dayStart = new Date(dt.getFullYear(), dt.getMonth(), dt.getDate()).getTime();
                const today = new Date();
                today.setHours(0, 0, 0, 0);
                return dayStart >= today.getTime();
            } catch {
                return true;
            }
        });

        if (selectedDates.size === futureDates.length) {
            setSelectedDates(new Set());
        } else {
            setSelectedDates(new Set(futureDates));
        }
    };

    const bulkAutoRegisterSelected = async () => {
        if (selectedDates.size === 0 || selectedUsers.size === 0) {
            setToast({ message: 'ユーザーと日付の両方を選択してください', type: 'info' });
            return;
        }

        const ok = window.confirm(
            '選択したユーザーと日付に対して自動登録を実行します。\n固定休希望と基本出勤時間が考慮され、すでに登録済みのシフトは変更されません。\nよろしいですか？',
        );
        if (!ok) return;

        try {
            setSaving(true);
            setBulkProcessing(true);
            const res = await axios.post(route('shifts.auto_register_selected'), {
                user_ids: Array.from(selectedUsers),
                dates: Array.from(selectedDates),
            });
            const data = res?.data ?? {};
            setSelectedDates(new Set());
            setSelectedUsers(new Set());

            setBulkResult({
                title: '選択日を自動登録 — 処理結果',
                message: data.message ?? '自動登録が完了しました。',
                summary: data.summary ?? {},
                results: Array.isArray(data.results) ? data.results : [],
                skipped: data.skipped ?? {},
                errors: Array.isArray(data.errors) ? data.errors : [],
            });
        } catch (err: unknown) {
            let msg = '自動登録に失敗しました';
            try {
                const j = err as { response?: { data?: { message?: string } } };
                if (j?.response?.data?.message) msg = j.response.data.message;
            } catch {
                // ignore extraction errors
            }
            setToast({ message: msg, type: 'error' });
        } finally {
            setSaving(false);
            setBulkProcessing(false);
        }
    };

    const bulkClearSelected = async () => {
        if (selectedDates.size === 0 || selectedUsers.size === 0) {
            setToast({ message: 'ユーザーと日付の両方を選択してください', type: 'info' });
            return;
        }

        const ok = window.confirm('選択したユーザーと日付の出勤（昼／夜）を空欄にします。\n「休」は対象外です。\nよろしいですか？');
        if (!ok) return;

        try {
            setSaving(true);
            setBulkProcessing(true);
            const res = await axios.post(route('shifts.clear_selected'), {
                user_ids: Array.from(selectedUsers),
                dates: Array.from(selectedDates),
            });
            const data = res?.data ?? {};
            setSelectedDates(new Set());
            setSelectedUsers(new Set());

            setBulkResult({
                title: '選択日を空欄に — 処理結果',
                message: data.message ?? '空欄処理が完了しました。',
                summary: data.summary ?? {},
                results: Array.isArray(data.results) ? data.results : [],
                skipped: data.skipped ?? {},
                errors: Array.isArray(data.errors) ? data.errors : [],
            });
        } catch (err: unknown) {
            let msg = '空欄処理に失敗しました';
            try {
                const j = err as { response?: { data?: { message?: string } } };
                if (j?.response?.data?.message) msg = j.response.data.message;
            } catch {
                // ignore extraction errors
            }
            setToast({ message: msg, type: 'error' });
        } finally {
            setSaving(false);
            setBulkProcessing(false);
        }
    };

    const togglePublishDate = async (date: string) => {
        try {
            const res = await axios.post(route('shifts.toggle_publish_date'), { date });
            const data = res?.data || {};
            const isPublished = data.is_published === true;

            // Update local state
            setPublishedDatesState((prev) => {
                const next = new Set(prev);
                if (isPublished) {
                    next.add(date);
                } else {
                    next.delete(date);
                }
                return next;
            });

            setToast({ message: data.message || '更新しました', type: 'success' });
        } catch (err: any) {
            let msg = '公開状態の切り替えに失敗しました';
            try {
                if (err?.response?.data?.message) msg = err.response.data.message;
            } catch {
                // ignore
            }
            setToast({ message: msg, type: 'error' });
        }
    };

    return (
        <div className="rounded border bg-white">
            <div className="p-2">
                <div className="mb-2 flex items-center justify-between">
                    <div className="flex items-center gap-2">
                        <Button size="sm" onClick={handlePrev} aria-label="前の4ヶ月">
                            <ChevronLeft className="h-4 w-4" />
                        </Button>
                        <div className="text-sm font-medium">
                            {currentYear}年{currentMonth + 1}月 〜{' '}
                            {(() => {
                                let endYear = currentYear;
                                let endMonth = currentMonth + 3;
                                while (endMonth > 11) {
                                    endYear += 1;
                                    endMonth -= 12;
                                }
                                return `${endYear}年${endMonth + 1}月`;
                            })()}
                        </div>
                        <Button size="sm" onClick={handleNext} aria-label="次の4ヶ月">
                            <ChevronRight className="h-4 w-4" />
                        </Button>
                    </div>
                    <div className="hidden items-center gap-2 md:flex">
                        <Button size="sm" variant="outline" onClick={toggleAllDates} aria-label="全日選択/解除" title="未来の全日付を選択/解除">
                            {selectedDates.size > 0 ? '全日解除' : '全日選択'}
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => {
                                if (selectedUsers.size === sortedUsers.length && sortedUsers.length > 0) {
                                    // if all users are already selected, deselect all
                                    setSelectedUsers(new Set());
                                    setSelectedDates(new Set());
                                } else {
                                    // select all users and all future dates
                                    setSelectedUsers(new Set(sortedUsers.map((u: any) => u.id)));
                                    const futureDates = visibleDays.filter((d) => {
                                        try {
                                            const dt = parseLocal(d);
                                            const dayStart = new Date(dt.getFullYear(), dt.getMonth(), dt.getDate()).getTime();
                                            const today = new Date();
                                            today.setHours(0, 0, 0, 0);
                                            return dayStart >= today.getTime();
                                        } catch {
                                            return true;
                                        }
                                    });
                                    setSelectedDates(new Set(futureDates));
                                }
                            }}
                            aria-label="一括選択/解除"
                            title="全ユーザーと全日付を一括選択/解除"
                        >
                            一括選択
                        </Button>
                        <Button
                            size="sm"
                            aria-label="自動登録"
                            onClick={async () => {
                                try {
                                    // confirm action
                                    const ok = window.confirm(
                                        'この操作は各ユーザーの勤務開始日から勤務終了日までの期間を昼出勤として一括登録します。\n固定休希望と基本出勤時間が考慮されます。\nすでに登録済みのシフトは変更されません。\nよろしいですか？',
                                    );
                                    if (!ok) return;
                                    setSaving(true);
                                    setBulkProcessing(true);
                                    const monthParam = `${currentYear}-${pad(currentMonth + 1)}-01`;
                                    const res = await axios.post(route('shifts.auto_register_employment_period'), { month: monthParam });
                                    const data = res?.data ?? {};
                                    setBulkResult({
                                        title: '自動登録（勤務期間） — 処理結果',
                                        message: data.message ?? '処理が完了しました。',
                                        summary: data.summary ?? {},
                                        results: Array.isArray(data.results) ? data.results : [],
                                        skipped: data.skipped ?? {},
                                        errors: Array.isArray(data.errors) ? data.errors : [],
                                    });
                                } catch (err: unknown) {
                                    let msg = '自動登録に失敗しました';
                                    try {
                                        const j = err as { response?: { data?: { message?: string } } };
                                        if (j?.response?.data?.message) msg = j.response.data.message;
                                    } catch {
                                        void 0;
                                    }
                                    setToast({ message: msg, type: 'error' });
                                } finally {
                                    setSaving(false);
                                    setBulkProcessing(false);
                                }
                            }}
                            disabled={saving}
                        >
                            自動登録
                        </Button>
                        <Button
                            size="sm"
                            onClick={bulkAutoRegisterSelected}
                            disabled={selectedDates.size === 0 || selectedUsers.size === 0 || saving}
                            aria-label="選択日を自動登録"
                        >
                            選択日を自動登録 ({selectedUsers.size}人 × {selectedDates.size}日)
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={bulkClearSelected}
                            disabled={selectedDates.size === 0 || selectedUsers.size === 0}
                            aria-label="選択日を空欄に"
                        >
                            選択日を空欄に ({selectedUsers.size}人 × {selectedDates.size}日)
                        </Button>
                        {saving && <div className="text-sm text-muted-foreground">保存中…</div>}
                    </div>
                </div>

                {/* ユーザー向けヒント: 月切替ボタンの下に表示（背景 + アイコン） */}
                <div className="mb-4 hidden md:block">
                    <div className="flex items-start gap-3 rounded border-l-4 border-yellow-200 bg-yellow-50 p-3 text-sm text-muted-foreground">
                        <Info className="h-5 w-5 flex-shrink-0 text-yellow-700" />
                        <div className="leading-tight">
                            <div>
                                ・<strong> 「確定」ボタン</strong>:
                                過去日にのみ表示されます。確定ボタンを押せば勤務時間と休憩時間が確定され、統計情報が正しく計算されます。
                            </div>
                            <div className="mt-1">
                                ・<strong> 「選択日を自動登録」ボタン</strong>:
                                ユーザーと日付のチェックボックスで選択した組み合わせに自動登録を適用します。固定休希望と基本出勤時間が考慮され、すでに登録済みの予定は変更されません。
                            </div>
                            <div className="mt-1">
                                ・<strong> 「自動登録」ボタン</strong>:
                                各ユーザーの勤務開始日から勤務終了日までの期間を昼出勤として一括登録します。固定休希望と基本出勤時間が考慮され、すでに登録済みのシフトは変更されません。
                            </div>
                            <div className="mt-1">
                                ・<strong>日別の詳細シフト</strong>:
                                日付を選択すると、その日の詳細シフトを編集できます。休憩登録や欠席の登録は日別の詳細から行ってください。
                            </div>
                            <div className="mt-1">・規定のシフト時間があるユーザーは自動で時間が変更されます。</div>
                        </div>
                    </div>
                </div>

                <div className="relative" style={{ height: 'calc(100vh - 100px)' }}>
                    {/* debug badge removed */}
                    <div
                        className="absolute top-0 left-0 z-40 hidden h-full items-center md:flex"
                        onClick={() => scrollViewport(-1)}
                        onPointerDown={() => scrollViewport(-1)}
                    >
                        <Button size="sm" aria-label="左にスクロール（1週間）">
                            <ArrowLeft className="h-4 w-4" />
                        </Button>
                    </div>
                    <div
                        className="absolute top-0 right-0 z-40 hidden h-full items-center md:flex"
                        onClick={() => scrollViewport(1)}
                        onPointerDown={() => scrollViewport(1)}
                    >
                        <Button size="sm" aria-label="右にスクロール（1週間）">
                            <ArrowRight className="h-4 w-4" />
                        </Button>
                    </div>

                    {/* カレンダーコンテナ */}
                    <div className="flex h-full overflow-hidden" style={{ margin: '0', marginLeft: '0', marginRight: '0' }} data-mobile-margin>
                        <style>{`
                            @media (min-width: 768px) {
                                [data-mobile-margin] {
                                    margin-left: 48px !important;
                                    margin-right: 48px !important;
                                }
                            }
                        `}</style>
                        {/* 左側: 固定ユーザー名列 */}
                        <div className="flex w-30 flex-shrink-0 flex-col border-r bg-white md:w-48">
                            {/* ヘッダー部分 */}
                            <div className="sticky top-0 z-30 flex h-30 items-end border-b bg-white p-2">
                                <div className="items-center gap-2">
                                    <input
                                        className="mr-2 hidden md:inline-block md:flex-shrink-0"
                                        type="checkbox"
                                        checked={selectedUsers.size === sortedUsers.length && sortedUsers.length > 0}
                                        onChange={toggleAllUsers}
                                        aria-label="すべてのユーザーを選択"
                                        title="すべてのユーザーを選択/解除"
                                    />
                                    <span className="text-sm font-medium">{`ユーザー名 (出勤日数)`}</span>
                                </div>
                            </div>

                            {/* ユーザー名一覧 */}
                            <div
                                className="flex-1 overflow-y-auto [&::-webkit-scrollbar]:hidden"
                                style={{
                                    scrollbarWidth: 'none',
                                    msOverflowStyle: 'none',
                                }}
                                id="user-scroll-container"
                                onScroll={(e) => {
                                    // 右側カレンダーエリアの縦スクロールと連動
                                    const calendarScrollContainer = document.getElementById('calendar-scroll-container');
                                    if (calendarScrollContainer) {
                                        calendarScrollContainer.scrollTop = e.currentTarget.scrollTop;
                                    }
                                }}
                            >
                                {users.map((u) => {
                                    const monthlyCounts = getMonthlyAttendanceCounts(u);
                                    return (
                                        <div key={`user-${u.id}`} className="flex h-20 flex-col border-b bg-white p-2" style={{ maxWidth: '12rem' }}>
                                            {/* 1行目: ユーザー名 */}
                                            <div className="flex items-center">
                                                <input
                                                    type="checkbox"
                                                    checked={selectedUsers.has(u.id)}
                                                    onChange={() => toggleUserSelection(u.id)}
                                                    aria-label={`ユーザー ${u.name} を選択`}
                                                    className="mr-2 hidden flex-shrink-0 md:inline-block"
                                                />
                                                <span className="flex items-center gap-1 truncate text-sm">
                                                    <span className="inline-block w-3 flex-shrink-0">
                                                        {u.has_car && (
                                                            <Car
                                                                className="h-3 w-3 rounded-full bg-violet-50 text-violet-600 shadow-sm"
                                                                title="車あり"
                                                            />
                                                        )}
                                                    </span>
                                                    <span className="inline-block w-3 text-right font-mono text-sm md:w-6">
                                                        {u.season_no ?? u.id}
                                                    </span>

                                                    <Tooltip>
                                                        <TooltipTrigger asChild>
                                                            <Link
                                                                href={route('users.show', { user: u.id })}
                                                                className="truncate text-sm text-blue-600 hover:underline"
                                                            >
                                                                <span className="md:hidden">{u.name.split(' ')[0] || u.name}</span>
                                                                <span className="hidden md:inline">{u.name}</span>
                                                            </Link>
                                                        </TooltipTrigger>
                                                        <TooltipContent side="right" align="start" className="max-w-xs text-left">
                                                            <UserDetailTooltipBody user={u} />
                                                        </TooltipContent>
                                                    </Tooltip>
                                                </span>
                                            </div>
                                            {/* ロール */}
                                            {Array.isArray((u as any).roles) && (u as any).roles.length > 0 && (
                                                <div className="mt-0.5 flex flex-wrap gap-0.5">
                                                    {((u as any).roles as Array<{ id: number; name: string }>).map((r) => (
                                                        <span
                                                            key={r.id}
                                                            className="inline-block rounded bg-slate-100 px-1 py-[1px] text-[9px] leading-tight text-slate-600"
                                                        >
                                                            {r.name}
                                                        </span>
                                                    ))}
                                                </div>
                                            )}
                                            {/* 勤務期間 */}
                                            <div className="mt-0.5 text-[10px] text-muted-foreground">
                                                {(() => {
                                                    const formatDate = (dateStr: string | null | undefined) => {
                                                        if (!dateStr) return '';
                                                        try {
                                                            const d = new Date(dateStr);
                                                            return `${d.getFullYear()}/${d.getMonth() + 1}/${d.getDate()}`;
                                                        } catch {
                                                            return '';
                                                        }
                                                    };
                                                    const start = formatDate(u.employment_start_date);
                                                    const end = formatDate(u.employment_end_date);
                                                    if (!start && !end) return null;
                                                    return (
                                                        <span>
                                                            {start || '?'}~{end || '?'}
                                                        </span>
                                                    );
                                                })()}
                                            </div>
                                            {/* 2行目: 月別出勤日数 */}
                                            <div className="mt-1 flex gap-2 text-[9px] text-muted-foreground">
                                                {monthlyCounts.map((mc, idx) => (
                                                    <span key={idx} className="whitespace-nowrap">
                                                        {mc.label} ({mc.count})
                                                    </span>
                                                ))}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>

                            {/* 左側統計フッター */}
                            <div className="flex h-20 flex-shrink-0 items-center border-t bg-gray-50 p-2">
                                <span className="text-sm font-medium">出勤数</span>
                            </div>
                        </div>

                        {/* 右側: スクロール可能なカレンダーエリア */}
                        <div className="flex flex-1 flex-col overflow-hidden">
                            <div
                                className="flex-1 overflow-auto [&::-webkit-scrollbar]:hidden"
                                style={{
                                    scrollbarWidth: 'thin',
                                    scrollbarColor: 'rgba(156, 163, 175, 0.5) transparent',
                                }}
                                id="calendar-scroll-container"
                                onScroll={(e) => {
                                    // 左側ユーザー名列の縦スクロールと連動
                                    const userScrollContainer = document.getElementById('user-scroll-container');
                                    if (userScrollContainer) {
                                        userScrollContainer.scrollTop = e.currentTarget.scrollTop;
                                    }

                                    // 統計フッターの横スクロールと連動
                                    const footerScrollContainer = document.getElementById('footer-scroll-container');
                                    if (footerScrollContainer) {
                                        footerScrollContainer.scrollLeft = e.currentTarget.scrollLeft;
                                    }
                                }}
                            >
                                <div className="min-w-full" style={{ minWidth: `${visibleDays.length * 48}px` }}>
                                    {/* ヘッダー行 */}
                                    <div className="sticky top-0 z-20 h-30 border-b bg-white">
                                        <div className="flex">
                                            {visibleDays.map((d) => {
                                                const dt = parseLocal(d);
                                                const isSat = dt.getDay() === 6;
                                                const isSun = dt.getDay() === 0;
                                                const isHoliday = (holidays || []).includes(d);
                                                const textClass = isHoliday || isSun ? 'text-red-600' : isSat ? 'text-blue-600' : '';
                                                const bgClass = isHoliday || isSun ? 'bg-red-50' : isSat ? 'bg-blue-50' : '';
                                                const tDate = new Date(dt.getFullYear(), dt.getMonth(), dt.getDate());
                                                const today = new Date();
                                                today.setHours(0, 0, 0, 0);
                                                const isToday = tDate.getTime() === today.getTime();

                                                return (
                                                    <div
                                                        key={d}
                                                        data-date={d}
                                                        className={`w-12 flex-shrink-0 border-r p-1 text-center ${isToday ? 'bg-green-100' : bgClass}`}
                                                    >
                                                        <div className="mb-1">
                                                            {(() => {
                                                                try {
                                                                    const dayStart = new Date(
                                                                        dt.getFullYear(),
                                                                        dt.getMonth(),
                                                                        dt.getDate(),
                                                                    ).getTime();
                                                                    const todayStart = new Date();
                                                                    todayStart.setHours(0, 0, 0, 0);
                                                                    const isPastCheckbox = dayStart < todayStart.getTime();
                                                                    if (isPastCheckbox) {
                                                                        // for past dates, show the confirm/unconfirm button only when there is at least one work record for the date
                                                                        if (hasWorkForDate(d)) {
                                                                            return (
                                                                                <ConfirmToggleButton
                                                                                    date={d}
                                                                                    shiftDetails={shiftDetails}
                                                                                    onToast={(m: string, t?: any) =>
                                                                                        setToast({ message: m, type: t })
                                                                                    }
                                                                                />
                                                                            );
                                                                        }
                                                                        return <div aria-hidden="true" style={{ height: '16px' }} />;
                                                                    }
                                                                } catch {
                                                                    // fall back to showing checkbox if parse fails
                                                                }
                                                                return (
                                                                    <input
                                                                        type="checkbox"
                                                                        checked={selectedDates.has(d)}
                                                                        onChange={() => toggleDateSelection(d)}
                                                                        aria-label={`日付 ${d} を選択`}
                                                                    />
                                                                );
                                                            })()}
                                                        </div>
                                                        <div className="flex flex-col items-center gap-1">
                                                            <Link
                                                                href={route('shifts.daily', { date: d })}
                                                                className={`inline-block cursor-pointer rounded px-1 py-0.5 select-none ${textClass} hover:bg-gray-100`}
                                                                title={`この日のタイムラインを見る: ${d}`}
                                                            >
                                                                <div className="text-xs">{`${dt.getMonth() + 1}/${dt.getDate()}`}</div>
                                                                <div className="text-[10px]">({weekdayShort(d)})</div>
                                                            </Link>
                                                            {/* button shown above (in the mb-1 area) for past dates */}
                                                        </div>
                                                        {/* 公開ボタン */}
                                                        <button
                                                            className={`mt-1 rounded border px-0.5 py-0.5 text-[10px] ${
                                                                publishedDatesState.has(d)
                                                                    ? 'border-green-300 bg-green-100 text-green-800'
                                                                    : 'border-gray-300 bg-gray-100 text-gray-700'
                                                            }`}
                                                            onClick={(e) => {
                                                                e.preventDefault();
                                                                togglePublishDate(d);
                                                            }}
                                                            title={publishedDatesState.has(d) ? 'クリックで公開を解除' : 'クリックで公開'}
                                                        >
                                                            {publishedDatesState.has(d) ? '公開中' : '非公開'}
                                                        </button>
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </div>

                                    {/* データ行（行単位でメモ化し、編集した行だけ再描画する） */}
                                    <div style={{ minHeight: 'calc(100vh - 300px)' }}>
                                        {users.map((u) => (
                                            <UserShiftRow
                                                key={`row-${u.id}`}
                                                user={u}
                                                visibleDays={visibleDays}
                                                dayMeta={dayMeta}
                                                rowValues={grid[u.id]}
                                                onChange={handleCellChange}
                                            />
                                        ))}
                                    </div>
                                </div>
                            </div>

                            {/* 右側統計フッター */}
                            <div
                                className="h-20 flex-shrink-0 overflow-x-auto border-t bg-gray-50 [&::-webkit-scrollbar]:hidden"
                                style={{
                                    scrollbarWidth: 'none',
                                    msOverflowStyle: 'none',
                                }}
                                id="footer-scroll-container"
                                onScroll={(e) => {
                                    // カレンダーエリアの横スクロールと連動
                                    const calendarScrollContainer = document.getElementById('calendar-scroll-container');
                                    if (calendarScrollContainer) {
                                        calendarScrollContainer.scrollLeft = e.currentTarget.scrollLeft;
                                    }
                                }}
                            >
                                <div className="flex" style={{ minWidth: `${visibleDays.length * 48}px` }}>
                                    {visibleDays.map((d) => {
                                        const dayCount = footerCounts.day[d] ?? 0;
                                        const nightCount = footerCounts.night[d] ?? 0;
                                        const lyDate = lastYearOf(d);
                                        const ly = lastYearCounts[lyDate] || { day: 0, night: 0 };
                                        return (
                                            <div
                                                key={d}
                                                className="flex h-full w-12 flex-shrink-0 items-center justify-center border-r p-1 text-center"
                                            >
                                                <div className="flex flex-col items-center gap-0.5">
                                                    <div className="text-[11px]">
                                                        <span className="inline-block rounded bg-yellow-100 px-1 py-0.5 text-black">
                                                            昼 {dayCount}
                                                        </span>
                                                    </div>
                                                    <div className="text-[11px]">
                                                        <span className="inline-block rounded bg-blue-100 px-1 py-0.5 text-black">
                                                            夜 {nightCount}
                                                        </span>
                                                    </div>
                                                    <Link
                                                        href={`/shifts/daily?date=${lyDate}`}
                                                        title={`${lyDate} の日間タイムライン（昨年参考）`}
                                                        onClick={(e) => e.stopPropagation()}
                                                        className="text-[9px] leading-tight text-indigo-600 underline hover:text-indigo-800"
                                                    >
                                                        昨 {ly.day}/{ly.night}
                                                    </Link>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                {toast && <Toast message={toast.message} type={toast.type} onClose={() => setToast(null)} />}
            </div>

            {/* 一括処理中のフルスクリーン・ローディング（操作をブロック） */}
            {bulkProcessing && (
                <div
                    className="fixed inset-0 z-[110] flex flex-col items-center justify-center bg-black/50"
                    role="alert"
                    aria-busy="true"
                    aria-live="assertive"
                    onClick={(e) => e.stopPropagation()}
                    onKeyDown={(e) => e.preventDefault()}
                >
                    <div className="h-12 w-12 animate-spin rounded-full border-4 border-white/30 border-t-white" />
                    <div className="mt-4 text-sm font-medium text-white">処理中です。しばらくお待ちください…</div>
                    <div className="mt-1 text-xs text-white/70">画面を閉じたり操作したりしないでください</div>
                </div>
            )}

            {bulkResult && (
                <div className="fixed inset-0 z-[100] flex items-center justify-center bg-black/40 p-4" role="dialog" aria-modal="true">
                    <div className="flex max-h-[85vh] w-full max-w-3xl flex-col overflow-hidden rounded-lg bg-white shadow-xl">
                        {/* ヘッダー */}
                        <div className="flex items-start justify-between border-b px-5 py-3">
                            <div>
                                <div className="text-base font-semibold">{bulkResult.title}</div>
                                <div className="mt-1 text-sm text-muted-foreground">{bulkResult.message}</div>
                            </div>
                            <button
                                type="button"
                                onClick={closeBulkResult}
                                className="ml-4 rounded px-2 py-1 text-sm text-muted-foreground hover:bg-slate-100"
                                aria-label="閉じる"
                            >
                                ✕
                            </button>
                        </div>

                        {/* 本文（スクロール） */}
                        <div className="flex-1 space-y-4 overflow-y-auto px-5 py-4">
                            {/* エラー（最優先で表示） */}
                            {bulkResult.errors.length > 0 && (
                                <div>
                                    <div className="mb-1 text-sm font-semibold text-red-700">エラー（{bulkResult.errors.length}件）</div>
                                    <div className="overflow-hidden rounded border border-red-200">
                                        <table className="w-full text-xs">
                                            <thead className="bg-red-50 text-red-800">
                                                <tr>
                                                    <th className="px-2 py-1 text-left">ユーザー</th>
                                                    <th className="px-2 py-1 text-left">日付</th>
                                                    <th className="px-2 py-1 text-left">内容</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {bulkResult.errors.map((e, i) => (
                                                    <tr key={`err-${i}`} className="border-t border-red-100">
                                                        <td className="px-2 py-1 whitespace-nowrap">{e.user_name}</td>
                                                        <td className="px-2 py-1 whitespace-nowrap">{e.date}</td>
                                                        <td className="px-2 py-1 text-red-700">{e.message}</td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            )}

                            {/* 反映できたもの */}
                            <div>
                                <div className="mb-1 text-sm font-semibold text-green-700">反映（{bulkResult.results.length}件）</div>
                                {bulkResult.results.length === 0 ? (
                                    <div className="rounded border bg-slate-50 px-3 py-2 text-xs text-muted-foreground">
                                        反映された項目はありません。
                                    </div>
                                ) : (
                                    <div className="max-h-64 overflow-y-auto rounded border">
                                        <table className="w-full text-xs">
                                            <thead className="sticky top-0 bg-slate-100 text-slate-700">
                                                <tr>
                                                    <th className="px-2 py-1 text-left">ユーザー</th>
                                                    <th className="px-2 py-1 text-left">日付</th>
                                                    <th className="px-2 py-1 text-left">内容</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {bulkResult.results.map((r, i) => (
                                                    <tr key={`res-${i}`} className="border-t">
                                                        <td className="px-2 py-1 whitespace-nowrap">{r.user_name}</td>
                                                        <td className="px-2 py-1 whitespace-nowrap">
                                                            {r.date}
                                                            {r.weekday ? `（${r.weekday}）` : ''}
                                                        </td>
                                                        <td className="px-2 py-1 text-muted-foreground">{r.detail}</td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                )}
                            </div>

                            {/* スキップ（理由ごとの件数） */}
                            {Object.keys(bulkResult.skipped).length > 0 && (
                                <div>
                                    <div className="mb-1 text-sm font-semibold text-slate-700">
                                        スキップ（{Object.values(bulkResult.skipped).reduce((a, b) => a + b, 0)}件）
                                    </div>
                                    <ul className="rounded border bg-slate-50 px-3 py-2 text-xs text-muted-foreground">
                                        {Object.entries(bulkResult.skipped).map(([reason, count]) => (
                                            <li key={reason} className="flex justify-between py-0.5">
                                                <span>{reason}</span>
                                                <span className="font-medium">{count}件</span>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </div>

                        {/* フッター */}
                        <div className="flex justify-end border-t px-5 py-3">
                            <Button size="sm" onClick={closeBulkResult}>
                                閉じて最新状態を表示
                            </Button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}

function ConfirmToggleButton({
    date,
    shiftDetails,
    onToast,
}: {
    date: string;
    shiftDetails?: any[];
    onToast?: (message: string, type?: 'success' | 'error' | 'info') => void;
}) {
    const [loading, setLoading] = useState(false);
    const [confirmed, setConfirmed] = useState<boolean | null>(null);

    // derive initial confirmed state from provided shiftDetails:
    // - if any work-type detail for the date has status 'scheduled', prefer showing the "確定" action (i.e. not confirmed)
    // - otherwise, if any work-type detail has status 'actual', treat as confirmed
    useEffect(() => {
        try {
            if (!shiftDetails) return;
            const dayStart = new Date(date + 'T00:00:00');
            const dayEnd = new Date(date + 'T23:59:59');
            const parseOrNull = (v: any) => {
                if (!v) return null;
                const s = String(v).replace(' ', 'T');
                const d = new Date(s);
                return isNaN(d.getTime()) ? null : d;
            };

            let hasScheduled = false;
            let hasActual = false;
            (shiftDetails || []).some((sd: any) => {
                try {
                    if (sd.type !== 'work') return false;
                    const s = parseOrNull(sd.start_time ?? sd.date);
                    const e = parseOrNull(sd.end_time ?? sd.start_time ?? sd.date);
                    if (!s || !e) return false;
                    const overlaps = s <= dayEnd && e >= dayStart;
                    if (!overlaps) return false;
                    if (sd.status === 'scheduled') {
                        hasScheduled = true;
                        return true; // stop early, scheduled takes priority
                    }
                    if (sd.status === 'actual') {
                        hasActual = true;
                    }
                    return false;
                } catch {
                    return false;
                }
            });

            if (hasScheduled) {
                setConfirmed(false);
            } else if (hasActual) {
                setConfirmed(true);
            } else {
                setConfirmed(null);
            }
        } catch {
            // ignore
        }
    }, [date, shiftDetails]);

    const toggle = async () => {
        setLoading(true);
        try {
            const res = await axios.post(route('shifts.toggle_confirm_date'), { date });
            const j = res.data || {};
            setConfirmed(j.confirmed === true);
            if (onToast) onToast(j.message || (j.confirmed ? '確定しました。' : '解除しました。'), 'success');
        } catch (e) {
            if (onToast) onToast('操作に失敗しました。', 'error');
        } finally {
            setLoading(false);
        }
    };

    return (
        <button
            className={`rounded border px-1 py-1 text-xs ${confirmed ? 'bg-green-100 text-green-800' : 'bg-white text-gray-700'}`}
            onClick={(e) => {
                e.preventDefault();
                toggle();
            }}
            disabled={loading}
            title="当日の勤務確定/解除"
        >
            {loading ? '...' : confirmed ? '解除' : '確定'}
        </button>
    );
}
