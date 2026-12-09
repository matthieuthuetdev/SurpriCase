document.addEventListener('click', async (event) => {
  const lotteryOpen = event.target.closest('[data-lottery-open]');
  if (lotteryOpen) {
    const root = lotteryOpen.closest('[data-lottery-event]');
    const modal = document.getElementById('lotteryWinModal');
    const error = modal?.querySelector('[data-lottery-error]');
    if (error) error.hidden = true;
    lotteryOpen.classList.add('is-opening');
    window.setTimeout(() => {
      lotteryOpen.closest('[data-lottery-stage]')?.classList.add('is-opened');
      const confetti = document.querySelector('[data-lottery-confetti]');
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
    }, 650);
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
      root.querySelector('[data-lottery-progress]').textContent = 'Vous avez ' + result.tickets + ' ticket' + (result.tickets > 1 ? 's' : '') + ' sur 5.' + (result.tickets === 5 ? ' Maximum de tickets atteint !' : ' Une prochaine boite pourra apparaitre au prochain passage horaire.');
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
  const progress = root?.querySelector('[data-lottery-progress]');
  const loginHint = root?.querySelector('[data-lottery-login]');
  const boxCount = root?.querySelector('[data-lottery-box-count]');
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
    const message = new SpeechSynthesisUtterance('Parachutage imminent !');
    message.lang = 'fr-FR';
    message.rate = 1;
    window.speechSynthesis.speak(message);
  }

  document.getElementById('lotteryWinModal')?.addEventListener('hidden.bs.modal', () => {
    root?.querySelector('[data-lottery-stage]')?.classList.remove('is-opened');
    root?.querySelector('[data-lottery-open]')?.classList.remove('is-opening');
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
        progress.textContent = 'Connectez-vous pour participer et conserver vos tickets pour le tirage.';
        return;
      }
      loginHint.hidden = true;
      progress.textContent = 'Vos tickets : ' + state.tickets + ' / 5.' + (state.tickets >= 5 ? ' Maximum atteint.' : '');
      if (state.pending) {
        stage.hidden = false;
        if (visibleDropId !== state.pending.id) {
          visibleDropId = state.pending.id;
          const elapsed = Math.max(0, Math.floor(Date.now() / 1000) - state.pending.scheduledAt);
          const duration = 45;
          const remainingSeconds = Math.max(0, duration - elapsed);
          const progressRatio = Math.min(1, elapsed / duration);
          stage.classList.remove('is-landed', 'is-falling');
          stage.style.setProperty('--drop-start', '10vh');
          stage.style.setProperty('--drop-end', (10 + 78 * progressRatio) + 'vh');
          stage.style.setProperty('--drop-duration', remainingSeconds + 's');
          void stage.offsetHeight;
          if (progressRatio >= 1) stage.classList.add('is-landed');
          else window.requestAnimationFrame(() => {
            stage.classList.add('is-falling');
            window.setTimeout(() => { stage.classList.remove('is-falling'); stage.classList.add('is-landed'); }, remainingSeconds * 1000);
          });
        }
        const remaining = Math.max(1, 5 - Math.floor(Math.min(1, (Date.now() / 1000 - state.pending.scheduledAt) / 45) * 4));
        boxCount.textContent = remaining + ' ticket' + (remaining > 1 ? 's' : '') + ' in the box';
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
