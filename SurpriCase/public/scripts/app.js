function showLotteryWin(ticket) {
  if (!ticket || ticket.dataset.opening === '1') return;
  ticket.dataset.opening = '1';
  ticket.classList.remove('is-pressing');
  ticket.classList.add('is-peeling');
  const modal = document.getElementById('lotteryWinModal');
  const error = modal?.querySelector('[data-lottery-error]');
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
      root.querySelector('[data-lottery-stage]')?.setAttribute('hidden', '');
      root.querySelector('[data-lottery-progress-text]').textContent = 'Vous avez ' + result.tickets + ' ticket' + (result.tickets > 1 ? 's' : '') + ' sur 5.' + (result.tickets === 5 ? ' Maximum de tickets atteint !' : ' Un prochain ticket pourra apparaitre au prochain passage horaire.');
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
  const voiceButton = document.querySelector('[data-lottery-voice]');
  const voiceStatus = document.querySelector('[data-lottery-voice-status]');
  if (!voiceButton && !root) return;

  const stage = root?.querySelector('[data-lottery-stage]');
  const loginHint = root?.querySelector('[data-lottery-login]');
  const progressText = root?.querySelector('[data-lottery-progress-text]');
  const voiceKey = 'surpricase_lottery_voice';
  const announcedKey = 'surpricase_lottery_announced';
  let voiceEnabled = false;
  let visibleDropId = null;
  try { voiceEnabled = window.localStorage.getItem(voiceKey) === '1'; } catch (error) {}
  function updateVoiceButton() {
    if (!voiceButton) return;
    voiceButton.setAttribute('aria-pressed', voiceEnabled ? 'true' : 'false');
    voiceButton.textContent = voiceEnabled ? 'Desactiver la voix' : 'Activer la voix';
    if (voiceStatus) voiceStatus.textContent = voiceEnabled ? 'Annonce vocale active.' : '';
  }
  updateVoiceButton();
  voiceButton?.addEventListener('click', () => {
    voiceEnabled = !voiceEnabled;
    try { window.localStorage.setItem(voiceKey, voiceEnabled ? '1' : '0'); } catch (error) {}
    updateVoiceButton();
    if (voiceEnabled && !('speechSynthesis' in window)) {
      if (voiceStatus) voiceStatus.textContent = 'La synthese vocale est indisponible dans ce navigateur.';
    }
  });

  if (!root) return;
  const endpoint = root.dataset.statusUrl;
  const visitToken = Array.from({length: 16}, () => Math.floor(Math.random() * 256).toString(16).padStart(2, '0')).join('');
  root.dataset.lotteryVisit = visitToken;
  const requestEndpoint = endpoint + '?visit=' + encodeURIComponent(visitToken);
  window.addEventListener('pagehide', () => {
    fetch(requestEndpoint + '&cancel=1', {method: 'GET', cache: 'no-store', keepalive: true, headers: {'Accept': 'application/json'}}).catch(() => {});
  });

  function announceIfImminent(state) {
    if (!voiceEnabled || !state.authenticated || state.tickets >= 5 || !state.nextAt || !('speechSynthesis' in window)) return;
    const secondsLeft = state.nextAt - Math.floor(Date.now() / 1000);
    if (secondsLeft <= 0 || secondsLeft > 30) return;
    let lastAnnounced = '';
    try { lastAnnounced = window.localStorage.getItem(announcedKey) || ''; } catch (error) {}
    if (lastAnnounced === String(state.nextAt)) return;
    try { window.localStorage.setItem(announcedKey, String(state.nextAt)); } catch (error) {}
    const message = new SpeechSynthesisUtterance('Votre ticket surprise arrive bientôt !');
    message.lang = 'fr-FR';
    message.rate = 1;
    window.speechSynthesis.speak(message);
  }

  document.getElementById('lotteryWinModal')?.addEventListener('hidden.bs.modal', () => {
    const ticket = root?.querySelector('[data-lottery-open]');
    ticket?.classList.remove('is-peeling', 'is-pressing');
    if (ticket) delete ticket.dataset.opening;
  });

  async function refreshLottery() {
    try {
      const response = await fetch(requestEndpoint, {cache: 'no-store', headers: {'Accept': 'application/json'}});
      if (!response.ok) return;
      const state = await response.json();
      announceIfImminent(state);
      if (!root) return;

      root.lotteryState = state;
      root.hidden = false;
      if (!state.authenticated) {
        loginHint.hidden = false;
        stage.hidden = true;
        progressText.textContent = '';
        return;
      }
      loginHint.hidden = true;
      progressText.textContent = 'Vos tickets : ' + state.tickets + ' / 5.' + (state.tickets >= 5 ? ' Maximum atteint.' : '');
      if (state.pending) {
        stage.hidden = false;
        if (visibleDropId !== state.pending.id) {
          visibleDropId = state.pending.id;
          const ticket = stage.querySelector('[data-lottery-open]');
          const hint = stage.querySelector('[data-lottery-sticker-hint]');
          stage.classList.toggle('is-sticky', Boolean(state.pending.requiresHold));
          if (ticket) {
            ticket.dataset.requiresHold = state.pending.requiresHold ? '1' : '0';
            ticket.classList.remove('is-peeling', 'is-pressing');
            delete ticket.dataset.opening;
            delete ticket.dataset.holdComplete;
          }
          if (hint) { hint.hidden = true; hint.textContent = ''; }
        }
      } else {
        stage.hidden = true;
        visibleDropId = null;
      }
    } catch (error) {}
  }

  refreshLottery();
  window.setInterval(refreshLottery, 8000);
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
