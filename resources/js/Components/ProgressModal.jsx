import { Button, Modal, Progress } from 'antd';

/** Ko‘p qadamli jarayon oynasi: har qadam alohida so‘rov, jurnalda faqat xatolar. */
export default function ProgressModal({
    open,
    title,
    current,
    total,
    logs,
    done,
    cancelled,
    onClose,
    onCancel,
    summary = null,
    doneAction = null,
    partial = 0,
}) {
    // partial — ketayotgan qadamning bajarilgan qismi (0–1): uzun qadamda chiziq bir joyda turib qolmasin.
    const percent = total > 0 ? Math.round(((current + partial) / total) * 100) : 0;
    const logText = logs.join('\n');

    return (
        <Modal
            open={open}
            title={title}
            closable={done}
            mask={{ closable: done }}
            keyboard={done}
            onCancel={onClose}
            footer={done ? (
                <>
                    {doneAction}
                    <Button type="primary" onClick={onClose}>
                        Yopish
                    </Button>
                </>
            ) : (
                <Button danger onClick={onCancel}>
                    Bekor qilish
                </Button>
            )}
            width={640}
            destroyOnHidden
        >
            <div className="space-y-4">
                <div>
                    <p className="mb-2 text-sm font-semibold text-ink">
                        Progress
                        {' '}
                        {current}
                        /
                        {total}
                        {' '}
                        (
                        {percent}
                        %)
                        {cancelled && !done ? ' — to‘xtatilmoqda...' : null}
                        {done && cancelled ? ' — bekor qilindi' : null}
                        {done && !cancelled ? ' — yakunlandi' : null}
                    </p>
                    <Progress
                        percent={percent}
                        status={done ? (cancelled || logs.length > 0 ? 'exception' : 'success') : 'active'}
                    />
                    {summary ? <div className="mt-2 text-sm text-ink-muted">{summary}</div> : null}
                </div>

                <div>
                    <p className="mb-2 text-sm font-semibold text-ink">
                        Xatolar / jurnal
                        {logs.length > 0 ? ` (${logs.length})` : ''}
                    </p>
                    <textarea
                        readOnly
                        value={logText || (done ? 'Xato yo‘q.' : 'Jarayon ketmoqda...')}
                        className="h-52 w-full resize-y rounded-lg border border-line bg-surface-muted px-3 py-2 font-mono text-xs leading-5 text-ink"
                    />
                </div>
            </div>
        </Modal>
    );
}
