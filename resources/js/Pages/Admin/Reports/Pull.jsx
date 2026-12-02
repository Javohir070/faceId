import { Link, router, usePage } from '@inertiajs/react';
import { App as AntApp, Button, Checkbox, DatePicker, Input, Select } from 'antd';
import dayjs from 'dayjs';
import { useMemo, useRef, useState } from 'react';
import AdminLayout from '../../../Layouts/AdminLayout';
import { route } from '../../../routes';
import PageHeader from '../../../Components/PageHeader';
import ProgressModal from '../../../Components/ProgressModal';
import StatusTag from '../../../Components/StatusTag';
import { httpError, postJson } from '../../../utils/http';

const reconciliationStatus = {
    ok: { tone: 'success', label: 'Mos' },
    mismatch: { tone: 'danger', label: 'Farq bor' },
    unreachable: { tone: 'neutral', label: 'Javob bermadi' },
};

const countOrDash = (value) => (value === null || value === undefined ? '—' : value);

const MAX_DAYS = 31;

/** Shuncha kun ketma-ket xato bersa, qurilmaning qolgan kunlari o‘tkaziladi: har biri ulanishni kutib qolmasin. */
const MAX_DEVICE_FAILURES = 2;

const emptyTotals = { imported: 0, duplicates: 0, invalid: 0, failed: 0 };

const totalsText = (totals) => `${totals.imported} yangi, ${totals.duplicates} takror, `
    + `${totals.invalid} identifikatorsiz (o‘tkazildi), ${totals.failed} kun xato.`;

const isFutureDay = (value) => value.isAfter(dayjs(), 'day');

export default function Pull({ devices = [], categories = [], reconciliations = [] }) {
    const { can = {} } = usePage().props;
    const { message } = AntApp.useApp();
    const [recheckingId, setRecheckingId] = useState(null);

    const recheck = (row) => {
        setRecheckingId(row.id);
        router.post(route('admin.reports.reconcile'), {
            device_id: row.device_id,
            date: row.date,
        }, {
            preserveScroll: true,
            onFinish: () => setRecheckingId(null),
        });
    };
    const [selectedIds, setSelectedIds] = useState([]);
    const [search, setSearch] = useState('');
    const [categoryFilter, setCategoryFilter] = useState(null);
    const [dateFrom, setDateFrom] = useState(dayjs().startOf('day'));
    const [dateTo, setDateTo] = useState(dayjs().endOf('day'));
    const [pulling, setPulling] = useState(false);
    const [progressOpen, setProgressOpen] = useState(false);
    const [progressCurrent, setProgressCurrent] = useState(0);
    const [progressTotal, setProgressTotal] = useState(0);
    const [progressLogs, setProgressLogs] = useState([]);
    const [progressDone, setProgressDone] = useState(false);
    const [progressCancelled, setProgressCancelled] = useState(false);
    const [totals, setTotals] = useState(emptyTotals);
    const abortRef = useRef(false);

    const filteredDevices = useMemo(() => {
        let rows = devices;

        if (categoryFilter) {
            rows = rows.filter((device) => device.category?.id === categoryFilter);
        }

        const query = search.trim().toLowerCase();

        if (!query) {
            return rows;
        }

        return rows.filter((device) => [
            device.name,
            device.ip_address,
            device.type_label,
            device.category?.name,
        ].some((value) => String(value || '').toLowerCase().includes(query)));
    }, [devices, categoryFilter, search]);

    const allFilteredSelected = filteredDevices.length > 0
        && filteredDevices.every((device) => selectedIds.includes(device.id));
    const someFilteredSelected = filteredDevices.some((device) => selectedIds.includes(device.id))
        && !allFilteredSelected;

    const toggleOne = (id, checked) => {
        setSelectedIds((prev) => (checked ? [...prev, id] : prev.filter((item) => item !== id)));
    };

    const toggleAll = (checked) => {
        const ids = filteredDevices.map((device) => device.id);
        setSelectedIds((prev) => {
            if (!checked) {
                return prev.filter((id) => !ids.includes(id));
            }

            return [...new Set([...prev, ...ids])];
        });
    };

    /** Bitta kun: javobda `next_position` bo‘lsa, shu kun o‘sha joydan davom etadi. Xato bo‘lsa matnini qaytaradi. */
    const pullDay = async (deviceId, date, addTotals) => {
        let position = 0;

        while (position !== null && !abortRef.current) {
            try {
                const response = await postJson(route('admin.reports.pull-one'), {
                    device_id: deviceId,
                    date,
                    position,
                });
                const result = await response.json().catch(() => null);

                if (!response.ok || !result) {
                    return httpError(response.status, result);
                }

                if (result.status !== 'success') {
                    return result.message || 'Noma’lum xato';
                }

                addTotals(result);
                position = result.next_position;
            } catch (error) {
                return error.message || 'Tarmoq xatosi';
            }
        }

        return null;
    };

    const submitPull = async () => {
        if (!dateFrom || !dateTo || selectedIds.length === 0) {
            return;
        }

        const dayCount = dateTo.startOf('day').diff(dateFrom.startOf('day'), 'day') + 1;

        if (dayCount > MAX_DAYS) {
            message.error(`Maksimal oraliq ${MAX_DAYS} kun. Qisqaroq sana tanlang.`);

            return;
        }

        const days = Array.from({ length: dayCount }, (_, index) => dateFrom.add(index, 'day').format('YYYY-MM-DD'));
        const selectedDevices = devices.filter((device) => selectedIds.includes(device.id));
        const sum = { ...emptyTotals };
        let current = 0;

        const addTotals = (result) => {
            sum.imported += result.imported;
            sum.duplicates += result.duplicates;
            sum.invalid += result.invalid;
            setTotals({ ...sum });
        };

        const addFailure = (count, line) => {
            sum.failed += count;
            setTotals({ ...sum });
            setProgressLogs((prev) => [...prev, line]);
        };

        const step = (count = 1) => {
            current += count;
            setProgressCurrent(current);
        };

        abortRef.current = false;
        setPulling(true);
        setProgressOpen(true);
        setProgressCurrent(0);
        setProgressTotal(days.length * selectedDevices.length);
        setProgressLogs([]);
        setProgressDone(false);
        setProgressCancelled(false);
        setTotals(emptyTotals);

        for (const device of selectedDevices) {
            let failures = 0;

            for (let i = 0; i < days.length && !abortRef.current; i += 1) {
                const error = await pullDay(device.id, days[i], addTotals);

                if (error === null) {
                    failures = 0;

                    if (!abortRef.current) {
                        step();
                    }

                    continue;
                }

                failures += 1;
                addFailure(1, `${device.name} (${device.ip_address}), ${days[i]}: ${error}`);
                step();

                const rest = days.length - i - 1;

                if (failures >= MAX_DEVICE_FAILURES && rest > 0) {
                    addFailure(rest, `${device.name} (${device.ip_address}): qolgan ${rest} kun o‘tkazildi.`);
                    step(rest);
                    break;
                }
            }

            if (abortRef.current) {
                break;
            }
        }

        setProgressDone(true);
        setPulling(false);

        if (abortRef.current) {
            message.warning(`Bekor qilindi: ${totalsText(sum)}`);
        } else if (sum.failed === 0) {
            message.success(`Tortib olish yakunlandi: ${totalsText(sum)}`);
        } else {
            message.error(`Tortib olish yakunlandi: ${totalsText(sum)}`);
        }
    };

    const canSubmit = selectedIds.length > 0 && dateFrom && dateTo && !pulling
        && !dateTo.isBefore(dateFrom, 'day');

    return (
        <AdminLayout title="Event tortish">
            <PageHeader
                title="Event tortish"
                subtitle="Tanlangan sana oralig‘ida qurilmalardan kirish/chiqish yozuvlarini tortib oladi. Takrorlar bazaga yozilmaydi."
                actions={can.reports ? (
                    <Link
                        href={route('admin.reports.index')}
                        className="inline-flex h-10 items-center rounded-lg border border-line px-4 text-sm font-semibold text-ink hover:bg-surface-muted"
                    >
                        Hisobotlarga qaytish
                    </Link>
                ) : null}
            />

            <ProgressModal
                open={progressOpen}
                title="Event tortish jarayoni"
                current={progressCurrent}
                total={progressTotal}
                logs={progressLogs}
                done={progressDone}
                cancelled={progressCancelled}
                summary={totalsText(totals)}
                doneAction={can.reports ? (
                    <Button
                        onClick={() => router.visit(route('admin.reports.index'), {
                            data: {
                                date_from: dateFrom.format('YYYY-MM-DD'),
                                date_to: dateTo.format('YYYY-MM-DD'),
                            },
                        })}
                    >
                        Hisobotlarni ko‘rish
                    </Button>
                ) : null}
                onCancel={() => {
                    abortRef.current = true;
                    setProgressCancelled(true);
                }}
                onClose={() => setProgressOpen(false)}
            />

            <div className="mb-5 rounded-xl border border-line bg-surface p-4 shadow-ambient">
                <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-4">
                    <DatePicker
                        className="w-full"
                        placeholder="Sana dan"
                        value={dateFrom}
                        onChange={(value) => setDateFrom(value)}
                        disabledDate={isFutureDay}
                        allowClear={false}
                    />
                    <DatePicker
                        className="w-full"
                        placeholder="Sana gacha"
                        value={dateTo}
                        onChange={(value) => setDateTo(value)}
                        disabledDate={isFutureDay}
                        allowClear={false}
                    />
                    <Select
                        allowClear
                        placeholder="Kategoriya"
                        className="w-full"
                        value={categoryFilter}
                        options={categories.map((item) => ({ value: item.id, label: item.name }))}
                        onChange={setCategoryFilter}
                    />
                    <Button
                        type="primary"
                        className="!font-bold"
                        loading={pulling}
                        disabled={!canSubmit}
                        onClick={submitPull}
                    >
                        {pulling
                            ? 'Tortib olinmoqda...'
                            : `Tortib olish${selectedIds.length ? ` (${selectedIds.length})` : ''}`}
                    </Button>
                </div>
            </div>

            <div className="rounded-xl border border-line bg-surface shadow-ambient">
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3">
                    <div>
                        <h2 className="text-base font-extrabold text-ink">Qurilmalar</h2>
                        <p className="mt-0.5 text-sm text-ink-muted">
                            Tanlangan:
                            {' '}
                            <span className="font-semibold text-ink">{selectedIds.length}</span>
                        </p>
                    </div>
                    <Input
                        allowClear
                        placeholder="Qidiruv..."
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        className="max-w-xs"
                    />
                </div>

                <div className="overflow-x-auto">
                    <table className="data-table devices-table min-w-full">
                        <thead>
                            <tr>
                                <th className="devices-table__checkbox">
                                    <Checkbox
                                        checked={allFilteredSelected}
                                        indeterminate={someFilteredSelected}
                                        onChange={(e) => toggleAll(e.target.checked)}
                                    />
                                </th>
                                <th className="w-12">№</th>
                                <th>Holat</th>
                                <th>IP</th>
                                <th className="col-name">Nomi</th>
                                <th>Tur</th>
                            </tr>
                        </thead>
                        <tbody>
                            {filteredDevices.length === 0 ? (
                                <tr>
                                    <td colSpan={6} className="py-10 text-center text-sm text-ink-muted">
                                        Qurilmalar topilmadi
                                    </td>
                                </tr>
                            ) : filteredDevices.map((device, index) => (
                                <tr
                                    key={device.id}
                                    className={selectedIds.includes(device.id) ? 'bg-brand-50/60' : undefined}
                                >
                                    <td className="devices-table__checkbox">
                                        <Checkbox
                                            checked={selectedIds.includes(device.id)}
                                            disabled={!device.has_credentials}
                                            onChange={(e) => toggleOne(device.id, e.target.checked)}
                                        />
                                    </td>
                                    <td className="font-medium text-ink-subtle">{index + 1}</td>
                                    <td>
                                        <StatusTag tone={device.is_online ? 'success' : 'neutral'}>
                                            {device.is_online ? 'Ulangan' : 'Ulanmagan'}
                                        </StatusTag>
                                    </td>
                                    <td className="font-medium">{device.ip_address}</td>
                                    <td className="font-medium">
                                        <div>{device.name}</div>
                                        {device.category?.name ? (
                                            <div className="text-xs font-medium text-ink-muted">
                                                {device.category.name}
                                            </div>
                                        ) : null}
                                    </td>
                                    <td className="font-medium">{device.type_label || '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            <div className="mt-5 rounded-xl border border-line bg-surface shadow-ambient">
                <div className="border-b border-line px-4 py-3">
                    <h2 className="text-base font-extrabold text-ink">Solishtirish</h2>
                    <p className="mt-0.5 text-sm text-ink-muted">
                        Har kecha 01:00 da qurilmadagi va tizimdagi kirish-chiqishlar solishtiriladi, yetishmagani
                        o‘zi tortib olinadi. Sonlar tizimdagi xodimlar bo‘yicha; begona — terminalda bor, lekin
                        tizimda yo‘q odamlar.
                    </p>
                </div>

                {/* Bo‘sh holat jadvaldan tashqarida: telefonda keng jadval ichida matn qirqilib qolardi. */}
                {reconciliations.length === 0 ? (
                    <p className="px-4 py-10 text-center text-sm text-ink-muted">
                        Hali solishtirish o‘tkazilmagan. Birinchi tekshiruv kechasi 01:00 da bo‘ladi.
                    </p>
                ) : (
                <div className="overflow-x-auto">
                    <table className="data-table min-w-full">
                        <thead>
                            <tr>
                                <th>Sana</th>
                                <th className="col-name">Qurilma</th>
                                <th className="text-right">Qurilmada</th>
                                <th className="text-right">Tizimda</th>
                                <th className="text-right">Tiklandi</th>
                                <th className="text-right">Begona</th>
                                <th>Holat</th>
                                <th>Tekshirildi</th>
                                <th className="text-right">Amal</th>
                            </tr>
                        </thead>
                        <tbody>
                            {reconciliations.map((row) => {
                                const status = reconciliationStatus[row.status] ?? reconciliationStatus.unreachable;

                                return (
                                    <tr key={row.id}>
                                        <td className="whitespace-nowrap font-medium tabular-nums">{row.date}</td>
                                        <td className="font-medium">{row.device_name || '—'}</td>
                                        <td className="text-right tabular-nums">{countOrDash(row.device_count)}</td>
                                        <td className="text-right tabular-nums">{countOrDash(row.system_count)}</td>
                                        <td className="text-right tabular-nums">{row.recovered || '—'}</td>
                                        <td className="text-right tabular-nums text-ink-muted">{countOrDash(row.strangers)}</td>
                                        <td>
                                            <StatusTag tone={status.tone} title={row.error || undefined}>
                                                {status.label}
                                            </StatusTag>
                                        </td>
                                        <td className="whitespace-nowrap text-sm tabular-nums text-ink-muted">{row.checked_at || '—'}</td>
                                        <td className="whitespace-nowrap text-right">
                                            <Button
                                                size="small"
                                                loading={recheckingId === row.id}
                                                disabled={recheckingId !== null && recheckingId !== row.id}
                                                onClick={() => recheck(row)}
                                            >
                                                Qayta tekshirish
                                            </Button>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
                )}
            </div>
        </AdminLayout>
    );
}
