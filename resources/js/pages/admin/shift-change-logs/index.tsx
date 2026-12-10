import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import AppSidebarLayout from '@/layouts/app/app-sidebar-layout';
import { type BreadcrumbItem, type PageProps } from '@/types';
import { Head, usePage } from '@inertiajs/react';
import axios from 'axios';
import { Pencil, Search, X } from 'lucide-react';
import React from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'シフト管理', href: route('shifts.index') },
    { title: 'シフト変更履歴', href: route('admin.shift-change-logs') },
];

type UserRef = { id: number; name: string } | null;

type ChangeLog = {
    id: number;
    causer: UserRef;
    user: UserRef;
    shift_date: string;
    from_state: string | null;
    to_state: string | null;
    source: string | null;
    memo: string | null;
    memo_updated_at: string | null;
    memo_updated_by: UserRef;
    created_at: string;
};

type Option = { id: number; name: string };

type Filters = {
    date_from?: string | null;
    date_to?: string | null;
    users?: number[];
    causers?: number[];
};

const PER_PAGE = 50;

// 状態ラベル & 色
const STATE_LABEL: Record<string, string> = { none: '空欄', day: '昼', night: '夜', leave: '休' };
const STATE_CLASS: Record<string, string> = {
    none: 'bg-gray-100 text-gray-600',
    day: 'bg-yellow-100 text-yellow-800',
    night: 'bg-blue-100 text-blue-800',
    leave: 'bg-red-100 text-red-800',
};

const SOURCE_LABEL: Record<string, string> = {
    manual: '手動編集',
    auto_register: '自動登録',
    auto_register_selected: '選択日を自動登録',
    clear_selected: '選択日を空欄に',
    mark_break: '休に変更',
};

const StateBadge = ({ state }: { state: string | null }) => {
    const key = state || 'none';
    return (
        <span className={`inline-block rounded px-2 py-0.5 text-xs font-medium ${STATE_CLASS[key] ?? STATE_CLASS.none}`}>
            {STATE_LABEL[key] ?? key}
        </span>
    );
};

export default function ShiftChangeLogsIndex() {
    const page = usePage<PageProps<Record<string, unknown>>>();
    const props = page.props as PageProps<Record<string, unknown>> & {
        logs?: { data: ChangeLog[]; current_page: number; last_page: number; total: number };
        filters?: Filters;
        userOptions?: Option[];
        causerOptions?: Option[];
    };

    const userOptions: Option[] = props.userOptions || [];
    const causerOptions: Option[] = props.causerOptions || [];
    const initialFilters = props.filters || {};

    // --- フィルタ状態 ---
    const [dateFrom, setDateFrom] = React.useState<string>(initialFilters.date_from || '');
    const [dateTo, setDateTo] = React.useState<string>(initialFilters.date_to || '');
    const [selectedUsers, setSelectedUsers] = React.useState<number[]>(initialFilters.users || []);
    const [selectedCausers, setSelectedCausers] = React.useState<number[]>(initialFilters.causers || []);

    // --- 一覧データ ---
    const initialItems: ChangeLog[] = (props.logs && props.logs.data) || [];
    const [items, setItems] = React.useState<ChangeLog[]>(initialItems);
    const [currentPage, setCurrentPage] = React.useState<number>((props.logs && props.logs.current_page) || 1);
    const [lastPage, setLastPage] = React.useState<number>((props.logs && props.logs.last_page) || 1);
    const [total, setTotal] = React.useState<number>((props.logs && props.logs.total) || initialItems.length);
    const [loadingMore, setLoadingMore] = React.useState(false);
    const [searching, setSearching] = React.useState(false);

    // --- メモ編集状態 ---
    const [editingId, setEditingId] = React.useState<number | null>(null);
    const [memoDraft, setMemoDraft] = React.useState('');
    const [savingMemo, setSavingMemo] = React.useState(false);

    // 日時フォーマット（JST）
    const formatJST = (iso?: string, withTime = true): string => {
        if (!iso) return '-';
        const d = new Date(iso);
        if (isNaN(d.getTime())) return iso;
        const opts: Intl.DateTimeFormatOptions = {
            timeZone: 'Asia/Tokyo',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        };
        if (withTime) {
            opts.hour = '2-digit';
            opts.minute = '2-digit';
            opts.second = '2-digit';
            opts.hour12 = false;
        }
        const parts = new Intl.DateTimeFormat('en-GB', opts).formatToParts(d);
        const map = Object.fromEntries(parts.map((p) => [p.type, p.value]));
        const base = `${map.year}/${map.month}/${map.day}`;
        return withTime ? `${base} ${map.hour}:${map.minute}:${map.second}` : base;
    };

    const buildParams = (pageNum: number) => ({
        page: pageNum,
        per_page: PER_PAGE,
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        users: selectedUsers.length ? selectedUsers : undefined,
        causers: selectedCausers.length ? selectedCausers : undefined,
    });

    const fetchPage = async (params: Record<string, unknown>, append: boolean) => {
        const res = await axios.get('/admin/shift-change-logs', { params });
        const newItems: ChangeLog[] = (res.data && res.data.logs) || [];
        setItems((cur) => (append ? cur.concat(newItems) : newItems));
        if (res.data && res.data.meta) {
            setCurrentPage(res.data.meta.current_page ?? 1);
            setLastPage(res.data.meta.last_page ?? 1);
            setTotal(res.data.meta.total ?? newItems.length);
        }
    };

    const applyFilters = async () => {
        try {
            setSearching(true);
            await fetchPage(buildParams(1), false);
        } catch {
            // ignore
        } finally {
            setSearching(false);
        }
    };

    const clearFilters = async () => {
        setDateFrom('');
        setDateTo('');
        setSelectedUsers([]);
        setSelectedCausers([]);
        try {
            setSearching(true);
            await fetchPage({ page: 1, per_page: PER_PAGE }, false);
        } catch {
            // ignore
        } finally {
            setSearching(false);
        }
    };

    const loadMore = async () => {
        try {
            setLoadingMore(true);
            await fetchPage(buildParams(currentPage + 1), true);
        } catch {
            // ignore
        } finally {
            setLoadingMore(false);
        }
    };

    const startEditMemo = (log: ChangeLog) => {
        setEditingId(log.id);
        setMemoDraft(log.memo || '');
    };

    const saveMemo = async (log: ChangeLog) => {
        try {
            setSavingMemo(true);
            const res = await axios.patch(route('admin.shift-change-logs.memo', log.id), { memo: memoDraft });
            const updated = res.data && res.data.log;
            setItems((cur) =>
                cur.map((it) =>
                    it.id === log.id
                        ? {
                              ...it,
                              memo: updated?.memo ?? null,
                              memo_updated_at: updated?.memo_updated_at ?? null,
                              memo_updated_by: updated?.memo_updated_by ?? null,
                          }
                        : it,
                ),
            );
            setEditingId(null);
            setMemoDraft('');
        } catch {
            // ignore
        } finally {
            setSavingMemo(false);
        }
    };

    return (
        <AppSidebarLayout breadcrumbs={breadcrumbs}>
            <Head title="シフト変更履歴" />

            <div className="p-4 sm:p-6 lg:p-8">
                <div className="mb-6">
                    <Heading title="シフト変更履歴" description="変更したシフトの履歴（メモの追記が可能）" />
                </div>

                {/* フィルタ */}
                <Card className="mb-6">
                    <CardHeader>
                        <CardTitle className="text-base">絞り込み</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                            <div>
                                <Label className="mb-1 block text-xs">変更日時（開始）</Label>
                                <Input type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
                            </div>
                            <div>
                                <Label className="mb-1 block text-xs">変更日時（終了）</Label>
                                <Input type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
                            </div>
                            <MultiSelect
                                label="対象ユーザー"
                                options={userOptions}
                                selected={selectedUsers}
                                onChange={setSelectedUsers}
                                allLabel="すべての対象ユーザー"
                            />
                            <MultiSelect
                                label="操作者"
                                options={causerOptions}
                                selected={selectedCausers}
                                onChange={setSelectedCausers}
                                allLabel="すべての操作者"
                            />
                        </div>

                        <div className="mt-4 flex items-center justify-end gap-2">
                            <Button variant="outline" onClick={clearFilters} disabled={searching}>
                                <X className="mr-2 h-4 w-4" />
                                クリア
                            </Button>
                            <Button onClick={applyFilters} disabled={searching}>
                                <Search className="mr-2 h-4 w-4" />
                                {searching ? '検索中...' : '検索'}
                            </Button>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>
                            変更履歴一覧
                            <span className="ml-2 text-sm font-normal text-muted-foreground">{total.toLocaleString()} 件</span>
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="whitespace-nowrap">変更日時</TableHead>
                                    <TableHead>操作者</TableHead>
                                    <TableHead>対象ユーザー</TableHead>
                                    <TableHead className="whitespace-nowrap">対象日</TableHead>
                                    <TableHead>変更内容</TableHead>
                                    <TableHead className="w-[28%]">メモ</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {items.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={6} className="py-8 text-center text-sm text-muted-foreground">
                                            該当する履歴はありません
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    items.map((log) => (
                                        <TableRow key={log.id}>
                                            <TableCell className="text-sm whitespace-nowrap text-gray-500">{formatJST(log.created_at)}</TableCell>
                                            <TableCell className="whitespace-nowrap">{log.causer?.name ?? '-'}</TableCell>
                                            <TableCell className="font-medium whitespace-nowrap">{log.user?.name ?? '-'}</TableCell>
                                            <TableCell className="text-sm whitespace-nowrap">{formatJST(log.shift_date, false)}</TableCell>
                                            <TableCell className="whitespace-nowrap">
                                                <div className="flex items-center gap-1">
                                                    <StateBadge state={log.from_state} />
                                                    <span className="text-muted-foreground">→</span>
                                                    <StateBadge state={log.to_state} />
                                                </div>
                                                {log.source && (
                                                    <div className="mt-0.5 text-[10px] text-muted-foreground">
                                                        {SOURCE_LABEL[log.source] ?? log.source}
                                                    </div>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {editingId === log.id ? (
                                                    <div className="space-y-2">
                                                        <Textarea
                                                            value={memoDraft}
                                                            onChange={(e) => setMemoDraft(e.target.value)}
                                                            rows={3}
                                                            placeholder="メモを入力"
                                                            className="text-sm"
                                                        />
                                                        <div className="flex gap-2">
                                                            <Button size="sm" onClick={() => saveMemo(log)} disabled={savingMemo}>
                                                                {savingMemo ? '保存中...' : '保存'}
                                                            </Button>
                                                            <Button
                                                                size="sm"
                                                                variant="outline"
                                                                onClick={() => setEditingId(null)}
                                                                disabled={savingMemo}
                                                            >
                                                                キャンセル
                                                            </Button>
                                                        </div>
                                                    </div>
                                                ) : (
                                                    <div className="group flex items-start justify-between gap-2">
                                                        <div className="min-w-0 flex-1">
                                                            {log.memo ? (
                                                                <div className="text-sm break-words whitespace-pre-wrap">{log.memo}</div>
                                                            ) : (
                                                                <span className="text-xs text-muted-foreground">（メモなし）</span>
                                                            )}
                                                            {log.memo_updated_at && (
                                                                <div className="mt-0.5 text-[10px] text-muted-foreground">
                                                                    {formatJST(log.memo_updated_at)}
                                                                    {log.memo_updated_by ? ` / ${log.memo_updated_by.name}` : ''}
                                                                </div>
                                                            )}
                                                        </div>
                                                        <button
                                                            type="button"
                                                            onClick={() => startEditMemo(log)}
                                                            className="flex-shrink-0 rounded p-1 text-blue-600 hover:bg-blue-50"
                                                            title={log.memo ? 'メモを編集' : 'メモを追記'}
                                                        >
                                                            <Pencil className="h-4 w-4" />
                                                        </button>
                                                    </div>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>

                        <div className="mt-4 flex items-center justify-center">
                            {currentPage < lastPage ? (
                                <Button variant="outline" onClick={loadMore} disabled={loadingMore}>
                                    {loadingMore ? '読み込み中...' : 'もっとみる'}
                                </Button>
                            ) : (
                                <div className="text-sm text-muted-foreground">これ以上、履歴はありません</div>
                            )}
                        </div>
                    </CardContent>
                </Card>
            </div>
        </AppSidebarLayout>
    );
}

// 複数選択ドロップダウン
function MultiSelect({
    label,
    options,
    selected,
    onChange,
    allLabel,
}: {
    label: string;
    options: Option[];
    selected: number[];
    onChange: (ids: number[]) => void;
    allLabel: string;
}) {
    const [open, setOpen] = React.useState(false);
    const ref = React.useRef<HTMLDivElement | null>(null);

    React.useEffect(() => {
        const onClick = (e: MouseEvent) => {
            if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false);
        };
        document.addEventListener('mousedown', onClick);
        return () => document.removeEventListener('mousedown', onClick);
    }, []);

    const toggle = (id: number) => {
        onChange(selected.includes(id) ? selected.filter((x) => x !== id) : [...selected, id]);
    };

    const buttonLabel = () => {
        if (selected.length === 0) return allLabel;
        if (selected.length === 1) {
            const o = options.find((x) => x.id === selected[0]);
            return o ? o.name : '1件選択中';
        }
        return `${selected.length}件選択中`;
    };

    return (
        <div ref={ref} className="relative">
            <Label className="mb-1 block text-xs">{label}</Label>
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                className="flex h-9 w-full items-center justify-between rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm"
            >
                <span className="truncate">{buttonLabel()}</span>
                <span className="ml-2 text-muted-foreground">▾</span>
            </button>
            {open && (
                <div className="absolute z-30 mt-1 max-h-64 w-full overflow-y-auto rounded-md border bg-white p-2 shadow-lg">
                    {options.length === 0 ? (
                        <div className="px-2 py-1 text-xs text-muted-foreground">選択肢がありません</div>
                    ) : (
                        <>
                            <div className="mb-1 flex justify-between px-1">
                                <button
                                    type="button"
                                    className="text-xs text-blue-600 hover:underline"
                                    onClick={() => onChange(options.map((o) => o.id))}
                                >
                                    全選択
                                </button>
                                <button type="button" className="text-xs text-blue-600 hover:underline" onClick={() => onChange([])}>
                                    全解除
                                </button>
                            </div>
                            {options.map((o) => (
                                <label key={o.id} className="flex cursor-pointer items-center gap-2 rounded px-2 py-1 text-sm hover:bg-slate-50">
                                    <input type="checkbox" checked={selected.includes(o.id)} onChange={() => toggle(o.id)} />
                                    <span className="truncate">{o.name}</span>
                                </label>
                            ))}
                        </>
                    )}
                </div>
            )}
        </div>
    );
}
