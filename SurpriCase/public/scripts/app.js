function showLotteryWin(ticket) {
  if (!ticket || ticket.dataset.opening === '1') return;
  ticket.dataset.opening = '1';
  ticket.classList.remove('is-pressing');
  ticket.classList.add('is-peeling');
  const modal = document.getElementById('lotteryWinModal');
  const error = modal?.querySelector('[data-lottery-error]');
  const lotteryState = document.querySelector('[data-lottery-event]')?.lotteryState;
  const previewNote = modal?.querySelector('[data-lottery-preview-note]');
  const chanceCopy = modal?.querySelector('[data-lottery-chance-copy]');
  const confirmButton = modal?.querySelector('[data-lottery-confirm]');
  if (previewNote) previewNote.hidden = !lotteryState?.preview;
  if (chanceCopy && lotteryState?.chancePercent !== undefined) chanceCopy.textContent = 'À chaque nouvelle page consultée, vous avez ' + lotteryState.chancePercent + ' % de chance de trouver un ticket.';
  if (confirmButton) confirmButton.textContent = lotteryState?.preview ? 'Fermer l’aperçu' : 'Récupérer mon ticket';
  if (error) error.hidden = true;
  const confetti = document.querySelector('[data-lottery-confetti]');
  window.setTimeout(() => {
    if (confetti) {
      confetti.replaceChildren(...Array.from({length: 42}, (_, index) => {
        const piece = document.createElement('span');
        piece.style.setProperty('--confetti-x', Math.random() * 100 + 'vw');
        piece.style.setProperty('--confetti-rotate', Math.random() * 360 + 'deg');
        piece.style.setProperty('--confetti-color', ['#a92f45','#d59a2a','#e8cfa1','#49786a','#e2774e'][index % 5]);
        piece.style.animationDelay = Math.random() * .45 + 's';
        confetti.append(piece);
        return piece;
      }));
      confetti.removeAttribute('hidden');
    }
    if (modal && window.bootstrap?.Modal) window.bootstrap.Modal.getOrCreateInstance(modal).show();
    window.setTimeout(() => confetti?.setAttribute('hidden', ''), 2400);
  }, 420);
}

let lotteryHoldTimer = null;
let lotteryHoldTicket = null;
document.addEventListener('pointerdown', (event) => {
  const ticket = event.target.closest('[data-lottery-open][data-requires-hold="1"]');
  if (!ticket || (event.pointerType === 'mouse' && event.button !== 0)) return;
  lotteryHoldTicket = ticket;
  ticket.classList.add('is-pressing');
  lotteryHoldTimer = window.setTimeout(() => {
    if (lotteryHoldTicket !== ticket) return;
    ticket.dataset.holdComplete = '1';
    showLotteryWin(ticket);
    lotteryHoldTicket = null;
    lotteryHoldTimer = null;
  }, 900);
});
function cancelLotteryHold() {
  if (lotteryHoldTimer) window.clearTimeout(lotteryHoldTimer);
  lotteryHoldTimer = null;
  lotteryHoldTicket?.classList.remove('is-pressing');
  lotteryHoldTicket = null;
}
document.addEventListener('pointerup', cancelLotteryHold);
document.addEventListener('pointercancel', cancelLotteryHold);

document.addEventListener('click', async (event) => {
  const lotteryOpen = event.target.closest('[data-lottery-open]');
  if (lotteryOpen) {
    if (lotteryOpen.dataset.holdComplete === '1') {
      delete lotteryOpen.dataset.holdComplete;
      return;
    }
    if (lotteryOpen.dataset.requiresHold === '1' && event.detail !== 0) {
      const hint = lotteryOpen.parentElement?.querySelector('[data-lottery-sticker-hint]');
      if (hint) {
        hint.textContent = 'Le ticket est bien collé ! Maintenez-le appuyé pour le décoller.';
        hint.hidden = false;
      }
      return;
    }
    showLotteryWin(lotteryOpen);
    return;
  }

  const lotteryConfirm = event.target.closest('[data-lottery-confirm]');
  if (lotteryConfirm) {
    const root = document.querySelector('[data-lottery-event]');
    const state = root?.lotteryState;
    const error = document.querySelector('[data-lottery-error]');
    if (!root || !state?.pending) return;
    if (state.preview) {
      state.pending = null;
      state.preview = false;
      document.querySelector('[data-lottery-stage]')?.setAttribute('hidden', '');
      const modal = document.getElementById('lotteryWinModal');
      if (modal && window.bootstrap?.Modal) window.bootstrap.Modal.getOrCreateInstance(modal).hide();
      return;
    }
    lotteryConfirm.disabled = true;
    try {
      const response = await fetch(root.dataset.claimUrl.replace('{id}', encodeURIComponent(state.pending.id)), {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json'},
        body: new URLSearchParams({_token: root.dataset.token, visit: root.dataset.lotteryVisit}),
      });
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.message || 'Le ticket n\'a pas pu etre enregistre. Reessayez.');
      state.tickets = result.tickets;
      state.pending = null;
      const modal = document.getElementById('lotteryWinModal');
      if (modal && window.bootstrap?.Modal) window.bootstrap.Modal.getOrCreateInstance(modal).hide();
      document.querySelector('[data-lottery-stage]')?.setAttribute('hidden', '');
    } catch (exception) {
      if (error) { error.textContent = exception.message; error.hidden = false; }
    } finally {
      lotteryConfirm.disabled = false;
    }
  }

  const futureDoor = event.target.closest('.recipient-door.door-locked');
  if (futureDoor) {
    event.preventDefault();
    const day = Number(futureDoor.dataset.tooEarlyDay);
    const daysLeft = Number(futureDoor.dataset.daysLeft);
    const dayWord = daysLeft === 1 ? 'jour' : 'jours';
    const message = daysLeft > 0
      ? 'Il reste ' + daysLeft + ' ' + dayWord + ' avant de pouvoir découvrir la case ' + day + ', le ' + day + ' décembre.'
      : 'Cette case n’est pas encore disponible.';
    const modalElement = document.getElementById('tooEarlyModal');
    const messageElement = modalElement?.querySelector('[data-too-early-message]');
    if (messageElement) messageElement.textContent = message;
    if (modalElement && window.bootstrap?.Modal) {
      window.bootstrap.Modal.getOrCreateInstance(modalElement).show();
    } else {
      window.alert(message);
    }
    return;
  }

  const quantityButton = event.target.closest('[data-quantity-change]');
  if (quantityButton) {
    const form = quantityButton.closest('[data-cart-form]');
    const plan = quantityButton.dataset.plan;
    const input = form?.querySelector(`[data-quantity="${plan}"]`);
    if (!input) return;
    const fields = [...form.querySelectorAll('[data-quantity]')];
    const count = fields.reduce((sum, field) => sum + Number(field.value), 0);
    const delta = Number(quantityButton.dataset.quantityChange);
    input.value = Math.max(0, Math.min(20, Number(input.value) + delta));
    updateCart(form);
    return;
  }

  const button = event.target.closest('[data-copy-link]');
  if (!button) return;
  const group = button.closest('[data-copy-group]');
  const input = group?.querySelector('[data-share-link]');
  const status = group?.querySelector('[data-copy-status]');
  if (!input || !status) return;
  try {
    if (navigator.clipboard && window.isSecureContext) await navigator.clipboard.writeText(input.value);
    else { input.focus(); input.select(); document.execCommand('copy'); }
    status.textContent = 'Lien copié dans le presse-papiers.';
  } catch (_) { status.textContent = 'Copiez le lien sélectionné.'; input.focus(); input.select(); }
});

(() => {
  const root = document.querySelector('[data-lottery-event]');
  const stage = document.querySelector('[data-lottery-stage]');
  if (!root || !stage) return;

  const bytes = new Uint8Array(16);
  if (window.crypto?.getRandomValues) window.crypto.getRandomValues(bytes);
  else bytes.forEach((_, index) => { bytes[index] = Math.floor(Math.random() * 256); });
  const visitToken = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
  root.dataset.lotteryVisit = visitToken;
  root.lotteryState = null;
  let previewActive = false;

  function placeTicket(pending) {
    const candidates = [...document.querySelectorAll('main p, main h1, main h2, main h3, main li, main .card-title')]
      .filter((element) => element.getClientRects().length && !element.querySelector('a, button, input, select, textarea, label'));
    const destination = candidates.length
      ? candidates[Math.floor(Math.random() * candidates.length)]
      : document.querySelector('main');
    if (destination) destination.append(stage);

    stage.classList.toggle('is-sticky', Boolean(pending.requiresHold));
    const ticket = stage.querySelector('[data-lottery-open]');
    const hint = stage.querySelector('[data-lottery-sticker-hint]');
    if (ticket) {
      ticket.dataset.requiresHold = pending.requiresHold ? '1' : '0';
      ticket.classList.remove('is-peeling', 'is-pressing');
      delete ticket.dataset.opening;
      delete ticket.dataset.holdComplete;
    }
    if (hint) { hint.hidden = true; hint.textContent = ''; }
    stage.hidden = false;
  }

  document.getElementById('lotteryWinModal')?.addEventListener('hidden.bs.modal', () => {
    const ticket = document.querySelector('[data-lottery-open]');
    ticket?.classList.remove('is-peeling', 'is-pressing');
    if (ticket) delete ticket.dataset.opening;
    const previewNote = document.querySelector('[data-lottery-preview-note]');
    const confirmButton = document.querySelector('[data-lottery-confirm]');
    if (previewNote) previewNote.hidden = true;
    if (confirmButton) confirmButton.textContent = 'Récupérer mon ticket';
  });

  document.addEventListener('keydown', (event) => {
    if (root.dataset.lotteryPreview !== '1' || event.repeat || event.ctrlKey || event.altKey || event.metaKey || event.key.toLowerCase() !== 'a' || document.getElementById('lotteryWinModal')?.classList.contains('show')) return;
    const target = event.target;
    if (target instanceof HTMLElement && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName))) return;
    if (root.lotteryState?.pending && !root.lotteryState.preview) return;
    event.preventDefault();
    root.lotteryState = root.lotteryState || {authenticated: true, tickets: 0};
    root.lotteryState.pending = {id: 'preview', requiresHold: Math.random() < 0.5};
    root.lotteryState.preview = true;
    previewActive = true;
    placeTicket(root.lotteryState.pending);
  });

  async function checkForTicket() {
    try {
      const endpoint = root.dataset.statusUrl + '?visit=' + encodeURIComponent(visitToken);
      const response = await fetch(endpoint, {cache: 'no-store', headers: {'Accept': 'application/json'}});
      if (!response.ok) return;
      const state = await response.json();
      if (previewActive) {
        root.lotteryState.tickets = state.tickets;
        root.lotteryState.chancePercent = state.chancePercent;
        const chanceCopy = document.querySelector('[data-lottery-chance-copy]');
        if (chanceCopy) chanceCopy.textContent = 'À chaque nouvelle page consultée, vous avez ' + state.chancePercent + ' % de chance de trouver un ticket.';
        return;
      }
      root.lotteryState = state;
      if (!state.authenticated || !state.pending) return;
      placeTicket(state.pending);
    } catch (error) {}
  }

  checkForTicket();
})();

function updateCart(form) {
  const fields = [...form.querySelectorAll('[data-quantity]')];
  const count = fields.reduce((sum, field) => sum + Number(field.value), 0);
  const total = fields.reduce((sum, field) => sum + Number(field.value) * Number(field.dataset.price), 0);
  const countOutput = form.querySelector('[data-cart-count]');
  const totalOutput = form.querySelector('[data-cart-total]');
  const submit = form.querySelector('[data-cart-submit]');
  if (countOutput) countOutput.textContent = String(count);
  if (totalOutput) totalOutput.textContent = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' }).format(total);
  if (submit) submit.disabled = count === 0;
  for (const button of form.querySelectorAll('[data-quantity-change="1"]')) {
    button.disabled = count >= 20;
  }
}

document.querySelectorAll('[data-cart-form]').forEach(updateCart);
