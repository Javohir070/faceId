import { EmptyState } from './PageHeader';

export default function TableShell({
    empty = false,
    emptyState,
    resource,
    createHref,
    onCreate,
    createLabel,
    footer,
    children,
}) {
    const hasFooter = Boolean(footer);

    return (
        <div className="table-shell sm:px-6 sm:py-5">
            {empty ? (
                emptyState || (
                    <EmptyState resource={resource} createHref={createHref} onCreate={onCreate} createLabel={createLabel} />
                )
            ) : (
                <>
                    <div className="overflow-x-auto sm:rounded-xl">{children}</div>
                    {hasFooter ? <div className="table-footer">{footer}</div> : null}
                </>
            )}
        </div>
    );
}
