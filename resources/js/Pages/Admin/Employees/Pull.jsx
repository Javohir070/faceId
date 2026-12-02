import { Link, router, usePage } from '@inertiajs/react';
import { App as AntApp, Button, Checkbox, Input, Select } from 'antd';
import { useMemo, useRef, useState } from 'react';
import AdminLayout from '../../../Layouts/AdminLayout';
import { route } from '../../../routes';
import PageHeader from '../../../Components/PageHeader';
import ProgressModal from '../../../Components/ProgressModal';
import StatusTag from '../../../Components/StatusTag';
import { httpError, postJson } from '../../../utils/http';

const emptyTotals = { created: 0, updated: 0, linked: 0, skipped: 0, faces: 0, failed: 0, devicesFailed: 0 };

const totalsText = (totals) => `${totals.created} yangi, ${totals.updated} yangilangan, ${totals.linked} bog‘langan, `
    + `${totals.skipped} o‘tkazildi, ${totals.faces} yuz, ${totals.failed} xodim xato, ${totals.devicesFailed} qurilma xato.`;

export default function Pull({ devices = [], categories = [] }) {
    const { can = {} } = usePage().props;
    const { message } = AntApp.useApp();
    const [selectedIds, setSelectedIds] = useState([]);
    const [search, setSearch] = useState('');
    const [categoryFilter, setCategoryFilter] = useState(null);
    const [pulling, setPulling] = useState(false);
    const [progressOpen, setProgressOpen] = useState(false);
    const [progressCurrent, setProgressCurrent] = useState(0);
    const [progressTotal, setProgressTotal] = useState(0);
    const [progressLogs, setProgressLogs] = useState([]);
    const [progressDone, setProgressDone] = useState(false);
    const [progressCancelled, setProgressCancelled] = useState(false);
    const [totals, setTotals] = useState(emptyTotals);
    const [activeDevice, setActiveDevice] = useState(null);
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
        const ids = filteredDevices
            .filter((device) => device.has_credentials)
            .map((device) => device.id);

        setSelectedIds((prev) => {
            if (!checked) {
                return prev.filter((id) => !ids.includes(id));
            }

            return [...new Set([...prev, ...ids])];
        });
    };

    /** Qurilmadagi xodimlarni sahifama-sahifa tortadi. Xato bo‘lsa matnini qaytaradi. */
    const pullDevice = async (device, onPage) => {
        let position = 0;

        while (position !== null && !abortRef.current) {
            try {
                const response = await postJson(route('admin.employees.pull-one'), {
                    device_id: device.id,
                    position,
                });
                const result = await response.json().catch(() => null);

                if (!response.ok || !result) {
                    return httpError(response.status, result);
                }

                if (result.status !== 'success') {
                    return result.message || 'Noma’lum xato';
                }

                onPage(result);
                position = result.next_position;
            } catch (error) {
                return error.message || 'Tarmoq xatosi';
            }
        }

        return null;
    };

    const submitPull = async () => {
        if (selectedIds.length === 0) {
            return;
        }

        const selectedDevices = devices.filter((device) => selectedIds.includes(device.id));
        const sum = { ...emptyTotals };

        const addLog = (line) => setProgressLogs((prev) => [...prev, line]);

        abortRef.current = false;
        setPulling(true);
        setProgressOpen(true);
        setProgressCurrent(0);
        setProgressTotal(selectedDevices.length);
        setProgressLogs([]);
        setProgressDone(false);
        setProgressCancelled(false);
        setTotals(emptyTotals);

        for (let i = 0; i < selectedDevices.length && !abortRef.current; i += 1) {
            const device = selectedDevices[i];
            let employeesFailed = 0;
            let reached = 0;

            setActiveDevice({ name: device.name, position: 0, total: 0 });

            const error = await pullDevice(device, (result) => {
                ['created', 'updated', 'linked', 'skipped', 'faces', 'failed'].forEach((key) => {
                    sum[key] += result[key];
                });
                employeesFailed += result.failed;
                reached = result.position;
                setTotals({ ...sum });
                setActiveDevice({ name: device.name, position: result.position, total: result.total });
            });

            if (employeesFailed > 0) {
                addLog(`${device.name} (${device.ip_address}): ${employeesFailed} xodim saqlanmadi, sababi server jurnalida.`);
            }

            if (error !== null) {
                sum.devicesFailed += 1;
                setTotals({ ...sum });
                addLog(`${device.name} (${device.ip_address})${reached > 0 ? `, ${reached} xodimdan keyin` : ''}: ${error}`);
            }

            if (!abortRef.current) {
                setActiveDevice(null);
                setProgressCurrent(i + 1);
            }
        }

        setProgressDone(true);
        setPulling(false);

        if (abortRef.current) {
            message.warning(`Bekor qilindi: ${totalsText(sum)}`);
        } else if (sum.failed + sum.devicesFailed === 0) {
            message.success(`Xodimlar tortildi: ${totalsText(sum)}`);
        } else {
            message.error(`Xodimlar tortildi: ${totalsText(sum)}`);
        }
    };

    const canSubmit = selectedIds.length > 0 && !pulling;

    return (
        <AdminLayout title="Xodim tortish">
            <PageHeader
                title="Xodim tortish"
                subtitle="Tanlangan qurilmalardan xodimlar va yuz rasmlarini tortib oladi. Bir xil JSHSHIR bilan dublikat yaratilmaydi."
                actions={(
                    <Link
                        href={route('admin.employees.index')}
                        className="inline-flex h-10 items-center rounded-lg border border-line px-4 text-sm font-semibold text-ink hover:bg-surface-muted"
                    >
                        Xodimlarga qaytish
                    </Link>
                )}
            />

            <ProgressModal
                open={progressOpen}
                title="Xodim tortish jarayoni"
                current={progressCurrent}
                total={progressTotal}
                partial={activeDevice?.total > 0 ? activeDevice.position / activeDevice.total : 0}
                logs={progressLogs}
                done={progressDone}
                cancelled={progressCancelled}
                summary={(
                    <>
                        {activeDevice ? (
                            <p>
                                {activeDevice.name}
                                {activeDevice.total > 0
                                    ? `: ${activeDevice.position}/${activeDevice.total} xodim`
                                    : ': tortilmoqda...'}
                            </p>
                        ) : null}
                        <p>{totalsText(totals)}</p>
                    </>
                )}
                doneAction={can.employees ? (
                    <Button onClick={() => router.visit(route('admin.employees.index'))}>
                        Xodimlarni ko‘rish
                    </Button>
                ) : null}
                onCancel={() => {
                    abortRef.current = true;
                    setProgressCancelled(true);
                }}
                onClose={() => setProgressOpen(false)}
            />

            <div className="mb-5 rounded-xl border border-line bg-surface p-4 shadow-ambient">
                <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                    <Select
                        allowClear
                        placeholder="Kategoriya"
                        className="w-full"
                        value={categoryFilter}
                        options={categories.map((item) => ({ value: item.id, label: item.name }))}
                        onChange={setCategoryFilter}
                    />
                    <Input
                        allowClear
                        placeholder="Qidiruv..."
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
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
        </AdminLayout>
    );
}
