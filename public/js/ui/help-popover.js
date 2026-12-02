import { eventBus } from '../core/event-bus.js';
import { getTopModalContainer } from '../core/modal-focus.js';

const EDGE = 12;
const GAP = 10;
const clamp = (value, min, max) => Math.max(min, Math.min(value, max));
let active = null;

function getVisibleAnchor(trigger) {
    if (!trigger.isConnected || trigger.disabled || trigger.closest('[hidden], .hidden, [inert]')) return null;
    const box = trigger.getBoundingClientRect();
    if (!box.width || !box.height || box.right <= 0 || box.bottom <= 0 ||
        box.left >= window.innerWidth || box.top >= window.innerHeight) return null;
    return box;
}

function positionHelp() {
    const { trigger, panel } = active;
    const anchor = getVisibleAnchor(trigger);
    if (!anchor) {
        closeHelpPopover();
        return;
    }

    const vw = document.documentElement.clientWidth;
    const vh = document.documentElement.clientHeight;
    const w = panel.getBoundingClientRect().width;
    const left = anchor.left - GAP;
    const right = anchor.right + GAP;
    const above = anchor.top - GAP - EDGE;
    const below = vh - anchor.bottom - GAP - EDGE;
    let side;
    if (trigger.dataset.helpSide === 'left' && left - EDGE >= w) side = 'left';
    else if (trigger.dataset.helpSide === 'left' && vw - right - EDGE >= w) side = 'right';
    else side = above >= below ? 'top' : 'bottom';

    const beside = side === 'left' || side === 'right';
    panel.style.maxHeight = `${beside ? vh - 2 * EDGE : Math.max(0, above, below)}px`;
    const box = panel.getBoundingClientRect();
    const h = box.height;
    const cx = (anchor.left + anchor.right) / 2;
    const cy = (anchor.top + anchor.bottom) / 2;
    const x = clamp(side === 'left' ? left - w : side === 'right' ? right : cx - w / 2, EDGE, vw - w - EDGE);
    const y = clamp(beside ? cy - h / 2 : side === 'top' ? anchor.top - GAP - h : anchor.bottom + GAP, EDGE, vh - h - EDGE);
    // The fallback's fixed containing block can be a scrolling modal with backdrop-filter.
    panel.style.left = `${x + (parseFloat(panel.style.left) || 0) - box.left}px`;
    panel.style.top = `${y + (parseFloat(panel.style.top) || 0) - box.top}px`;
    panel.style.setProperty('--help-arrow-offset', `${beside ? clamp(cy - y, 16, h - 16) : clamp(cx - x, 16, w - 16)}px`);
    panel.dataset.side = side;
}

function dismissOutside(event) {
    if (!active.trigger.contains(event.target) && !active.panel.contains(event.target)) closeHelpPopover();
}
function followScroll(event) {
    if (!active.panel.contains(event.target)) positionHelp();
}

function closeFromButton() {
    closeHelpPopover({ restoreFocus: true });
}

export function closeHelpPopover({ triggerId, restoreFocus = false } = {}) {
    if (!active || (triggerId && active.trigger.id !== triggerId)) return false;
    const { trigger, panel, home, observer, parentModal, closeButton } = active;
    active = null;
    observer?.disconnect();
    closeButton.removeEventListener('click', closeFromButton);
    document.removeEventListener('click', dismissOutside, true);
    document.removeEventListener('focusin', dismissOutside);
    document.removeEventListener('scroll', followScroll, true);
    window.removeEventListener('resize', positionHelp);
    if (panel.isConnected) panel.hidePopover?.();
    panel.hidden = true;
    home.appendChild(panel);
    trigger.setAttribute('aria-expanded', 'false');
    if (restoreFocus && getTopModalContainer() === parentModal && getVisibleAnchor(trigger)) {
        trigger.focus({ preventScroll: true });
    }
    return true;
}

export function toggleHelpPopover(trigger, beforeOpen) {
    if (active?.trigger === trigger) {
        closeHelpPopover({ restoreFocus: true });
        return;
    }
    const parentModal = getTopModalContainer();
    if (parentModal && !parentModal.contains(trigger)) return;
    const panel = document.getElementById(trigger.getAttribute('aria-controls'));
    const closeButton = panel?.querySelector('.modal-close-btn');
    if (!closeButton || !getVisibleAnchor(trigger)) return;
    closeHelpPopover();
    beforeOpen?.();
    const home = panel.parentElement;
    // Keep the popover in the trigger's Tab order and inside the active parent modal.
    trigger.after(panel);
    panel.hidden = false;
    if (typeof panel.showPopover === 'function') {
        panel.setAttribute('popover', 'manual');
        panel.showPopover();
    }
    const entry = active = { trigger, panel, home, parentModal, closeButton, observer: null };
    positionHelp();
    if (active !== entry) return;
    if (typeof IntersectionObserver === 'function') {
        entry.observer = new IntersectionObserver(([item]) => {
            if (active === entry && !item.isIntersecting) closeHelpPopover();
        });
        entry.observer.observe(trigger);
    }
    trigger.setAttribute('aria-expanded', 'true');
    closeButton.addEventListener('click', closeFromButton);
    closeButton.focus({ preventScroll: true });
    document.addEventListener('click', dismissOutside, true);
    document.addEventListener('focusin', dismissOutside);
    document.addEventListener('scroll', followScroll, true);
    window.addEventListener('resize', positionHelp);
}

eventBus.on('modal-stack:changed', () => {
    if (active && active.parentModal !== getTopModalContainer()) closeHelpPopover();
});
