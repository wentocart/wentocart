import { useCallback, useEffect, useRef, useState } from 'react';
import Button from './Button';
import Icon from './Icon';
import { ui } from './classes';
import { t } from './i18n';

/*
 * One confirm dialog for the whole admin.
 *
 *   if (!(await confirmDialog({ message: 'Delete this page? It cannot be undone.' }))) return;
 *
 * `confirmDialog('text')` also works. Options: title, message, confirmLabel,
 * cancelLabel, tone ('danger' | 'warning' | 'info'), consequence (false to skip
 * the automatic "This cannot be undone." on one-line delete prompts). Resolves true / false.
 * <ConfirmHost /> is mounted once by the admin Layout (inside GrowlProvider).
 * Pages without the Layout (sign-in screens) fall back to the browser prompt.
 */

let openHandler = null;

function normalize(input) {
    const options = typeof input === 'string' || input == null ? { message: input } : { ...input };
    let message = options.message == null ? '' : String(options.message).trim();
    const tone = options.tone || 'danger';
    // Plain "Delete X?" prompts get the consequence spelled out. Admin deletes
    // are permanent (there is no trash), so say so unless the caller wrote its own.
    if (tone === 'danger' && !options.confirmLabel && options.consequence !== false) {
        const bare = message.replace(/“[^”]*”|"[^"]*"/g, 'x');
        if (/^[^.?!]+\?$/.test(bare)) {
            message = `${message} ${t('admin.confirm.cannot_undo', 'This cannot be undone.')}`;
        }
    }

    return {
        title: options.title || (tone === 'danger'
            ? t('admin.confirm.title_danger', 'Are you sure?')
            : t('admin.confirm.title', 'Please confirm')),
        message,
        confirmLabel: options.confirmLabel || (tone === 'danger'
            ? t('admin.confirm.delete', 'Delete')
            : t('admin.confirm.continue', 'Continue')),
        cancelLabel: options.cancelLabel || t('admin.confirm.cancel', 'Cancel'),
        tone,
        input: options.input ? { label: options.input.label || '', value: options.input.value ?? '', placeholder: options.input.placeholder || '' } : null,
    };
}

export function confirmDialog(input) {
    const options = normalize(input);
    if (!openHandler) {
        return Promise.resolve(typeof window !== 'undefined' ? window.confirm(options.message || options.title) : false);
    }

    return new Promise((resolve) => openHandler(options, resolve));
}

/**
 * Ask for one line of text. Resolves the trimmed text, or null when cancelled.
 *   const reason = await promptDialog({ title: 'Reject seller', label: 'Rejection reason' });
 */
export function promptDialog({ title, message = '', label = '', value = '', placeholder = '', confirmLabel } = {}) {
    const options = normalize({
        title: title || label,
        message,
        tone: 'info',
        confirmLabel: confirmLabel || t('admin.confirm.ok', 'OK'),
        input: { label, value, placeholder },
    });
    if (!openHandler) {
        return Promise.resolve(typeof window !== 'undefined' ? window.prompt(label || options.title, value) : null);
    }

    return new Promise((resolve) => openHandler(options, resolve));
}

const toneIcon = {
    danger: { wrap: ui.confirmIconDanger, icon: 'alert-triangle' },
    warning: { wrap: ui.confirmIconWarning, icon: 'alert-triangle' },
    info: { wrap: ui.confirmIconInfo, icon: 'info' },
};

export function ConfirmHost() {
    const [state, setState] = useState(null);
    const confirmRef = useRef(null);
    const cancelRef = useRef(null);
    const restoreRef = useRef(null);

    useEffect(() => {
        openHandler = (options, resolve) => {
            restoreRef.current = typeof document !== 'undefined' ? document.activeElement : null;
            setState((prev) => {
                // A second prompt while one is open cancels the first.
                prev?.resolve(false);
                return { ...options, resolve };
            });
        };

        return () => {
            openHandler = null;
        };
    }, []);

    const inputRef = useRef(null);
    const close = useCallback((answer) => {
        setState((prev) => {
            if (prev?.input) {
                prev.resolve(answer ? String(inputRef.current?.value ?? '').trim() : null);
            } else {
                prev?.resolve(answer);
            }
            return null;
        });
        const restore = restoreRef.current;
        restoreRef.current = null;
        if (restore && typeof restore.focus === 'function') {
            window.setTimeout(() => restore.focus(), 0);
        }
    }, []);

    useEffect(() => {
        if (!state) {
            return undefined;
        }
        // Destructive prompts start on Cancel so a stray Enter does not delete.
        if (state.input) {
            inputRef.current?.focus();
            inputRef.current?.select();
        } else {
            (state.tone === 'danger' ? cancelRef : confirmRef).current?.focus();
        }
        const onKey = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                close(false);
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [state, close]);

    if (!state) {
        return null;
    }

    const tone = toneIcon[state.tone] || toneIcon.danger;

    return (
        <div className={ui.confirmBackdrop} role="presentation" onClick={() => close(false)}>
            <div
                className={ui.confirmPanel}
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="wento-confirm-title"
                aria-describedby={state.message ? 'wento-confirm-message' : undefined}
                onClick={(e) => e.stopPropagation()}
            >
                <div className={ui.confirmBody}>
                    <span className={tone.wrap} aria-hidden>
                        <Icon name={tone.icon} />
                    </span>
                    <div className="min-w-0">
                        <h2 id="wento-confirm-title" className={ui.confirmTitle}>{state.title}</h2>
                        {state.message ? (
                            <p id="wento-confirm-message" className={ui.confirmMessage}>{state.message}</p>
                        ) : null}
                        {state.input ? (
                            <label className="mt-3 block text-sm">
                                {state.input.label && state.input.label !== state.title ? <span className="mb-1 block text-neutral-700">{state.input.label}</span> : null}
                                <input
                                    ref={inputRef}
                                    type="text"
                                    defaultValue={state.input.value}
                                    placeholder={state.input.placeholder}
                                    aria-label={state.input.label || state.title}
                                    className={ui.input}
                                    onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); close(true); } }}
                                />
                            </label>
                        ) : null}
                    </div>
                </div>
                <div className={ui.modalFoot}>
                    <Button ref={cancelRef} variant="secondary" type="button" onClick={() => close(false)}>
                        {state.cancelLabel}
                    </Button>
                    <Button
                        ref={confirmRef}
                        variant={state.tone === 'danger' ? 'dangerSolid' : 'primary'}
                        type="button"
                        onClick={() => close(true)}
                    >
                        {state.confirmLabel}
                    </Button>
                </div>
            </div>
        </div>
    );
}
