import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppSidebarLayout from '@/layouts/app/app-sidebar-layout';
import { type Activity, type BreadcrumbItem, type PageProps, type PaginatedResponse } from '@/types';
import { Head, usePage } from '@inertiajs/react';
import axios from 'axios';
import { Search, X } from 'lucide-react';
import React from 'react';

// パンくずリスト
const breadcrumbs: BreadcrumbItem[] = [
    { title: '各種設定', href: '#' },
    { title: '活動ログ', href: route('admin.activity-logs') },
];

type CauserOption = { id: number; name: string };

type Filters = {
    date_from?: string | null;
    date_to?: string | null;
    causers?: number[];
    keyword?: string | null;
};

const PER_PAGE = 25;

// キーワードに一致する部分を <mark> でハイライトする
const highlight = (text: string, keyword: string): React.ReactNode => {
    if (!keyword) return text;
    const kw = keyword.trim();
    if (kw === '') return text;
    // 正規表現の特殊文字をエスケープ
    const escaped = kw.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const re = new RegExp(`(${escaped})`, 'gi');
    const parts = text.split(re);
    const kwLower = kw.toLowerCase();
    return parts.map((part, i) =>
        part.toLowerCase() === kwLower ? (
            <mark key={i} className="rounded bg-yellow-200 px-0.5 text-black">
                {part}
            </mark>
        ) : (
            <React.Fragment key={i}>{part}</React.Fragment>
        ),
    );
};

export default function ActivityLogsIndex() {
    const page = usePage<PageProps<Record<string, unknown>>>();
    const props = page.props as PageProps<Record<string, unknown>> & {
        activities?: PaginatedResponse<Activity>;
        filters?: Filters;
        causerOptions?: CauserOption[];
    };

    const causerOptions: CauserOption[] = props.causerOptions || [];
    const initialFilters = props.filters || {};

    // --- フィルタ状態 ---
    const [dateFrom, setDateFrom] = React.useState<string>(initialFilters.date_from || '');
    const [dateTo, setDateTo] = React.useState<string>(initialFilters.date_to || '');
    const [selectedCausers, setSelectedCausers] = React.useState<number[]>(initialFilters.causers || []);
    const [keyword, setKeyword] = React.useState<string>(initialFilters.keyword || '');
    // 実際に結果へ適用されている（＝ハイライトに使う）キーワード
    const [appliedKeyword, setAppliedKeyword] = React.useState<string>(initialFilters.keyword || '');

    // 操作者ドロップダウンの開閉
    const [causerOpen, setCauserOpen] = React.useState(false);
    const causerRef = React.useRef<HTMLDivElement | null>(null);

    React.useEffect(() => {
        const onClick = (e: MouseEvent) => {
            if (causerRef.current && !causerRef.current.contains(e.target as Node)) {
                setCauserOpen(false);
            }
        };
        document.addEventListener('mousedown', onClick);
        return () => document.removeEventListener('mousedown', onClick);
    }, []);

    // --- 一覧データ状態 ---
    const initialItems: Activity[] = (props.activities && (props.activities.data as Activity[])) || [];
    const [items, setItems] = React.useState<Activity[]>(initialItems);
    const [currentPage, setCurrentPage] = React.useState<number>((props.activities && (props.activities.current_page as number)) || 1);
    const [lastPage, setLastPage] = React.useState<number>((props.activities && (props.activities.last_page as number)) || 1);
    const [total, setTotal] = React.useState<number>((props.activities && (props.activities.total as number)) || initialItems.length);
    const [loadingMore, setLoadingMore] = React.useState(false);
    const [searching, setSearching] = React.useState(false);

    // ISO 日時文字列を日本時間に変換して yyyy/mm/dd hh:mi:ss 形式で返す
    const formatJST = (iso?: string): string => {
        if (!iso) return '-';
        const d = new Date(iso);
        if (isNaN(d.getTime())) return iso;
        const parts = new Intl.DateTimeFormat('en-GB', {
            timeZone: 'Asia/Tokyo',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hour12: false,
        }).formatToParts(d);
        const map = Object.fromEntries(parts.map((p) => [p.type, p.value]));
        return `${map.year}/${map.month}/${map.day} ${map.hour}:${map.minute}:${map.second}`;
    };

    const buildParams = (pageNum: number) => ({
        page: pageNum,
        per_page: PER_PAGE,
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        causers: selectedCausers.length ? selectedCausers : undefined,
        keyword: keyword || undefined,
    });

    // フィルタ適用（1ページ目から取得し直す）
    const applyFilters = async () => {
        try {
            setSearching(true);
            const res = await axios.get('/admin/activity-logs', { params: buildParams(1) });
            const newItems: Activity[] = (res.data && res.data.activities) || [];
            setItems(newItems);
            setCurrentPage(1);
            setAppliedKeyword(keyword.trim());
            if (res.data && res.data.meta) {
                setLastPage(res.data.meta.last_page ?? 1);
                setTotal(res.data.meta.total ?? newItems.length);
            }
        } catch {
            // ignore
        } finally {
            setSearching(false);
        }
    };

    const clearFilters = async () => {
        setDateFrom('');
        setDateTo('');
        setSelectedCausers([]);
        setKeyword('');
        try {
            setSearching(true);
            const res = await axios.get('/admin/activity-logs', { params: { page: 1, per_page: PER_PAGE } });
            const newItems: Activity[] = (res.data && res.data.activities) || [];
            setItems(newItems);
            setCurrentPage(1);
            setAppliedKeyword('');
            if (res.data && res.data.meta) {
                setLastPage(res.data.meta.last_page ?? 1);
                setTotal(res.data.meta.total ?? newItems.length);
            }
        } catch {
            // ignore
        } finally {
            setSearching(false);
        }
    };

    const loadMore = async () => {
        const next = currentPage + 1;
        try {
            setLoadingMore(true);
            const res = await axios.get('/admin/activity-logs', { params: buildParams(next) });
            const newItems: Activity[] = (res.data && res.data.activities) || [];
            setItems((cur) => cur.concat(newItems));
            setCurrentPage(next);
            if (res.data && res.data.meta && typeof res.data.meta.last_page === 'number') {
                setLastPage(res.data.meta.last_page);
            }
        } catch {
            // ignore
        } finally {
            setLoadingMore(false);
        }
    };

    const toggleCauser = (id: number) => {
        setSelectedCausers((cur) => (cur.includes(id) ? cur.filter((x) => x !== id) : [...cur, id]));
    };

    const causerButtonLabel = () => {
        if (selectedCausers.length === 0) return 'すべての操作者';
        if (selectedCausers.length === 1) {
            const u = causerOptions.find((o) => o.id === selectedCausers[0]);
            return u ? u.name : '1人選択中';
        }
        return `${selectedCausers.length}人選択中`;
    };

    const subjectText = (a: Activity) => (a.subject_type ? `${a.subject_type.split('\\').pop()} #${a.subject_id}` : '-');

    return (
        <AppSidebarLayout breadcrumbs={breadcrumbs}>
            <Head title="活動ログ" />

            <div className="p-4 sm:p-6 lg:p-8">
                <div className="mb-6">
                    <Heading title="活動ログ" description="モデルの変更履歴を表示（変更前後の値を含む）" />
                </div>

                {/* フィルタ */}
                <Card className="mb-6">
                    <CardHeader>
                        <CardTitle className="text-base">絞り込み</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                            {/* 日時（期間指定） */}
                            <div>
                                <Label className="mb-1 block text-xs">日時（開始）</Label>
                                <Input type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
                            </div>
                            <div>
                                <Label className="mb-1 block text-xs">日時（終了）</Label>
                                <Input type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
                            </div>

                            {/* 操作者（複数選択） */}
                            <div ref={causerRef} className="relative">
                                <Label className="mb-1 block text-xs">操作者</Label>
                                <button
                                    type="button"
                                    onClick={() => setCauserOpen((v) => !v)}
                                    className="flex h-9 w-full items-center justify-between rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm"
                                >
                                    <span className="truncate">{causerButtonLabel()}</span>
                                    <span className="ml-2 text-muted-foreground">▾</span>
                                </button>
                                {causerOpen && (
                                    <div className="absolute z-30 mt-1 max-h-64 w-full overflow-y-auto rounded-md border bg-white p-2 shadow-lg">
                                        {causerOptions.length === 0 ? (
                                            <div className="px-2 py-1 text-xs text-muted-foreground">操作者がいません</div>
                                        ) : (
                                            <>
                                                <div className="mb-1 flex justify-between px-1">
                                                    <button
                                                        type="button"
                                                        className="text-xs text-blue-600 hover:underline"
                                                        onClick={() => setSelectedCausers(causerOptions.map((o) => o.id))}
                                                    >
                                                        全選択
                                                    </button>
                                                    <button
                                                        type="button"
                                                        className="text-xs text-blue-600 hover:underline"
                                                        onClick={() => setSelectedCausers([])}
                                                    >
                                                        全解除
                                                    </button>
                                                </div>
                                                {causerOptions.map((o) => (
                                                    <label key={o.id} className="flex cursor-pointer items-center gap-2 rounded px-2 py-1 text-sm hover:bg-slate-50">
                                                        <input
                                                            type="checkbox"
                                                            checked={selectedCausers.includes(o.id)}
                                                            onChange={() => toggleCauser(o.id)}
                                                        />
                                                        <span className="truncate">{o.name}</span>
                                                    </label>
                                                ))}
                                            </>
                                        )}
                                    </div>
                                )}
                            </div>

                            {/* キーワード（イベント・対象・詳細を横断検索） */}
                            <div>
                                <Label className="mb-1 block text-xs">キーワード（イベント・対象・詳細）</Label>
                                <Input
                                    type="text"
                                    value={keyword}
                                    onChange={(e) => setKeyword(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') applyFilters();
                                    }}
                                    placeholder="キーワードを入力"
                                />
                            </div>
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
                            活動ログ一覧
                            <span className="ml-2 text-sm font-normal text-muted-foreground">検索結果: {total.toLocaleString()} 件</span>
                        </CardTitle>
                    </CardHeader>

                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>日時</TableHead>
                                    <TableHead>操作者</TableHead>
                                    <TableHead>イベント</TableHead>
                                    <TableHead>対象</TableHead>
                                    <TableHead>詳細</TableHead>
                                </TableRow>
                            </TableHeader>

                            <TableBody>
                                {items.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={5} className="py-8 text-center text-sm text-muted-foreground">
                                            該当するログはありません
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    items.map((a) => (
                                        <TableRow key={a.id}>
                                            <TableCell className="text-sm whitespace-nowrap text-gray-500">{formatJST(a.created_at)}</TableCell>
                                            <TableCell>
                                                {(() => {
                                                    if (!a.causer) return '-';
                                                    if ('name' in a.causer && a.causer.name) return a.causer.name;
                                                    return (a.causer as { id?: number }).id ?? 'user';
                                                })()}
                                            </TableCell>
                                            <TableCell>{highlight(a.description || '', appliedKeyword)}</TableCell>
                                            <TableCell className="whitespace-nowrap">{highlight(subjectText(a), appliedKeyword)}</TableCell>
                                            <TableCell>
                                                <details>
                                                    <summary className="cursor-pointer text-blue-600">表示</summary>
                                                    <pre className="text-xs whitespace-pre-wrap">
                                                        {highlight(JSON.stringify(a.properties, null, 2), appliedKeyword)}
                                                    </pre>
                                                </details>
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>

                        {/* もっと見るボタン */}
                        <div className="mt-4 flex items-center justify-center">
                            {currentPage < lastPage ? (
                                <Button variant="outline" onClick={loadMore} disabled={loadingMore}>
                                    {loadingMore ? '読み込み中...' : 'もっとみる'}
                                </Button>
                            ) : (
                                <div className="text-sm text-muted-foreground">これ以上、ログはありません</div>
                            )}
                        </div>
                    </CardContent>
                </Card>
            </div>
        </AppSidebarLayout>
    );
}
