document.addEventListener('click', async (event) => {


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
  const root = document.querySelector('[data-chest]');
  if (root) {
    const startButton = root.querySelector('[data-chest-start]');
    const formWrap = root.querySelector('[data-chest-form-wrap]');
    const form = root.querySelector('[data-chest-form]');
    const timer = root.querySelector('[data-chest-timer]');
    const lockTime = root.querySelector('[data-chest-lock-time]');
    const message = root.querySelector('[data-chest-message]');
    const showMessage = (text, danger = true) => {
      if (!message) return;
      message.textContent = text;
      message.className = danger ? 'small text-danger mt-2 mb-0' : 'alert alert-success mt-3';
    };
    let remaining = Number(root.dataset.attemptSeconds || 0);
    const updateTimer = () => {
      if (!timer || !formWrap) return;
      timer.textContent = String(Math.max(0, remaining));
      if (remaining <= 0) {
        formWrap.hidden = true;
        if (startButton) startButton.hidden = false;
        showMessage('Le délai de 30 secondes est écoulé. Cette tentative compte parmi vos trois essais.');
      }
    };
    if (remaining > 0) {
      updateTimer();
      const interval = window.setInterval(() => { remaining -= 1; updateTimer(); if (remaining <= 0) window.clearInterval(interval); }, 1000);
    }
    let lockRemaining = Number(root.dataset.lockSeconds || 0);
    if (lockRemaining > 0 && lockTime) {
      const updateLock = () => {
        const hours = Math.floor(lockRemaining / 3600);
        const minutes = Math.floor((lockRemaining % 3600) / 60);
        lockTime.textContent = hours + ' h ' + minutes + ' min';
        if (lockRemaining <= 0) window.location.reload();
      };
      updateLock();
      const lockInterval = window.setInterval(() => { lockRemaining -= 1; updateLock(); if (lockRemaining <= 0) window.clearInterval(lockInterval); }, 1000);
    }
    startButton?.addEventListener('click', async () => {
      startButton.disabled = true;
      try {
        const response = await fetch(root.dataset.startUrl, {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded','Accept':'application/json'}, body:new URLSearchParams({_token:root.dataset.token})});
        const result = await response.json();
        if (result.status === 'active') {
          remaining = Number(result.seconds || 30);
          if (formWrap) formWrap.hidden = false;
          if (startButton) startButton.hidden = true;
          updateTimer();
          const interval = window.setInterval(() => { remaining -= 1; updateTimer(); if (remaining <= 0) window.clearInterval(interval); }, 1000);
        } else if (result.status === 'locked') {
          showMessage('Trop de tentatives. Le coffre est verrouillé pendant 24 heures.');
        } else if (result.status === 'draw_closed') {
          showMessage('Le tirage est termin\u00e9. Merci d\u2019avoir particip\u00e9.');
        } else if (result.status === 'solved' || result.status === 'practice_solved') {
          showMessage(result.status === 'practice_solved' ? 'Code reconnu. Ce compte ne participe pas au tirage.' : 'Vous avez déjà tenté le coffre.', false);
        }
      } catch (_) { showMessage('Impossible de démarrer la tentative. Rechargez la page et réessayez.'); }
      finally { if (startButton && root.dataset.solved !== '1') startButton.disabled = false; }
    });
    form?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const submit = form.querySelector('button[type="submit"]');
      if (submit) submit.disabled = true;
      try {
        const response = await fetch(root.dataset.submitUrl, {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded','Accept':'application/json'}, body:new URLSearchParams({_token:root.dataset.token,code:form.elements.code.value})});
        const result = await response.json();
        if (result.status === 'won') {
          if (formWrap) formWrap.hidden = true;
          root.dataset.solved = '1';
          const ticketCount = Number(result.ticketCount || 0);
          const chances = Number(result.totalChances || 0);
          showMessage(chances > 0
            ? 'Bravo ! Vous avez ouvert le coffre. Vos ' + ticketCount + ' ticket(s) vous donnent maintenant ' + chances + ' chances au tirage.'
            : 'Bravo ! Vous avez ouvert le coffre. Vous n\u2019avez aucun ticket pour participer au tirage.', false);
        } else if (result.status === 'practice_solved') {
          if (formWrap) formWrap.hidden = true;
          showMessage('Code reconnu. Ce compte est exclu du tirage.', false);
        } else if (result.status === 'incorrect' || result.status === 'expired') {
          if (formWrap) formWrap.hidden = true;
          if (startButton) startButton.hidden = false;
          const left = Number(result.attemptsLeft || 0);
          showMessage(result.status === 'expired' ? 'Le délai est dépassé. Il vous reste ' + left + ' tentative(s).' : 'Code incorrect. Il vous reste ' + left + ' tentative(s).');
        } else if (result.status === 'locked') {
          if (formWrap) formWrap.hidden = true;
          if (startButton) startButton.hidden = true;
          showMessage('Trois tentatives ont échoué. Le coffre est verrouillé pendant 24 heures.');
        } else if (result.status === 'draw_closed') {
          if (formWrap) formWrap.hidden = true;
          if (startButton) startButton.hidden = true;
          showMessage('Le tirage est termin\u00e9. Merci d\u2019avoir particip\u00e9.');
        } else if (result.status === 'not_started') {
          if (formWrap) formWrap.hidden = true;
          if (startButton) startButton.hidden = false;
          showMessage('Commencez une nouvelle tentative. Le compte à rebours de 30 secondes démarre alors.');
        } else if (result.status === 'solved') {
          showMessage('Vous avez déjà tenté le coffre.', false);
        }
      } catch (_) { showMessage('Le code n’a pas pu être vérifié. Réessayez.'); }
      finally { if (submit) submit.disabled = false; }
    });
  }

  const clueRoot = document.querySelector('[data-chest-clue]');
  if (!clueRoot) return;
  const paper = clueRoot.querySelector('[data-chest-paper]');
  if (!paper) return;
  const candidates = [...document.querySelectorAll('main p, main h1, main h2, main h3, main li, main .card-title')]
    .filter((element) => element.getClientRects().length && !element.querySelector('a, button, input, select, textarea, label'));
  const destination = candidates.length ? candidates[Math.floor(Math.random() * candidates.length)] : document.querySelector('main');
  const showPaper = () => {
    if (destination) destination.append(clueRoot);
    clueRoot.hidden = false;
  };
  if (clueRoot.dataset.adminPreview === '1') {
    document.addEventListener('keydown', (event) => {
      const target = event.target;
      const isEditing = target instanceof HTMLElement && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName));
      if (event.key.toLowerCase() !== 'a' || event.altKey || event.ctrlKey || event.metaKey || isEditing || !clueRoot.hidden) return;
      showPaper();
    });
  } else {
    showPaper();
  }
  paper.addEventListener('click', async () => {
    paper.disabled = true;
    try {
      const response = await fetch(clueRoot.dataset.url, {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded','Accept':'application/json'}, body:new URLSearchParams({_token:clueRoot.dataset.token,clue_token:clueRoot.dataset.clueToken})});
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || 'Papier indisponible');
      paper.hidden = true;
      const clue = clueRoot.querySelector('[data-chest-paper-clue]');
      if (clue) { clue.textContent = result.fragment || '----'; clue.hidden = false; }
    } catch (_) { paper.disabled = false; }
  });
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

(() => {
  const event = document.querySelector('[data-lottery-draw]');
  if (!event) return;

  const endpoint = event.dataset.stateUrl;
  const message = event.querySelector('[data-lottery-message]');
  let countdown = event.querySelector('[data-lottery-countdown]');
  const wheelWrap = event.querySelector('[data-lottery-wheel-wrap]');
  const wheel = event.querySelector('[data-lottery-wheel]');
  const result = event.querySelector('[data-lottery-result]');
  const palette = ['#9e3447', '#c28b38', '#7d5368', '#b4534b', '#745071', '#bd7045', '#8e3441', '#a77a3d'];
  let state = {status: event.dataset.status || 'upcoming', scheduledAtIso: event.dataset.scheduledAt || ''};
  let serverOffsetMs = 0;
  let entriesSignature = '';
  let animationFrame = 0;
  let stoppedPolling = false;
  let pollingInterval = 0;

  const formatRemaining = (milliseconds) => {
    const seconds = Math.max(0, Math.floor(milliseconds / 1000));
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const remainder = seconds % 60;
    const clock = [hours, minutes, remainder].map((part) => String(part).padStart(2, '0')).join(':');
    return days > 0 ? `${days} j ${clock}` : clock;
  };

  const setMessage = (prefix) => {
    if (!message) return;
    if (!countdown) {
      countdown = document.createElement('strong');
      countdown.dataset.lotteryCountdown = '';
    }
    message.replaceChildren(document.createTextNode(`${prefix} `), countdown);
  };

  const targetRotation = () => {
    const names = Array.isArray(state.entries) ? state.entries : [];
    const segment = Number(state.winningSegment);
    if (!names.length || !Number.isInteger(segment) || segment < 0 || segment >= names.length) return 360 * 300;
    const centerAngle = (segment + 0.5) * (360 / names.length);
    return (360 * 300) + ((360 - centerAngle) % 360);
  };

  const renderWheel = () => {
    const names = Array.isArray(state.entries) ? state.entries : [];
    const signature = names.join('\u0000');
    if (signature === entriesSignature || !wheel) return;
    entriesSignature = signature;
    wheel.replaceChildren();
    if (!names.length) {
      wheel.style.background = 'conic-gradient(#9e3447 0deg 360deg)';
      return;
    }

    const segmentAngle = 360 / names.length;
    const stops = names.map((_, index) => `${palette[index % palette.length]} ${index * segmentAngle}deg ${(index + 1) * segmentAngle}deg`);
    wheel.style.background = `conic-gradient(${stops.join(',')})`;
    const labels = document.createDocumentFragment();
    names.forEach((name, index) => {
      const label = document.createElement('span');
      label.className = 'lottery-wheel-label';
      label.textContent = name;
      label.style.setProperty('--angle', `${(index + 0.5) * segmentAngle}deg`);
      labels.append(label);
    });
    wheel.append(labels);
    wheel.setAttribute('aria-label', `Roue du tirage au sort avec ${names.length} tickets.`);
  };

  const animateWheel = () => {
    if (animationFrame) cancelAnimationFrame(animationFrame);
    if (!wheel || !state.startedAtIso || !state.endsAtIso) return;
    const start = Date.parse(state.startedAtIso);
    const end = Date.parse(state.endsAtIso);
    const finishRotation = targetRotation();
    const durationSeconds = Math.max(1, (end - start) / 1000);
    const initialSpeedFactor = (360 * durationSeconds) / finishRotation;

    const frame = () => {
      const now = Date.now() + serverOffsetMs;
      const progress = Math.max(0, Math.min(1, (now - start) / Math.max(1, end - start)));
      const eased = Math.max(0, Math.min(1,
        initialSpeedFactor * progress
        + (3 - 2 * initialSpeedFactor) * progress * progress
        + (initialSpeedFactor - 2) * progress * progress * progress
      ));
      wheel.style.transform = `rotate(${finishRotation * eased}deg)`;
      if (progress < 1) animationFrame = requestAnimationFrame(frame);
      else animationFrame = 0;
    };
    frame();
  };

  const paint = () => {
    const now = Date.now() + serverOffsetMs;
    const scheduled = state.scheduledAtIso ? Date.parse(state.scheduledAtIso) : NaN;
    const ends = state.endsAtIso ? Date.parse(state.endsAtIso) : NaN;

    if (state.status === 'upcoming') {
      wheelWrap.hidden = true;
      result.hidden = true;
      if (countdown) countdown.textContent = Number.isFinite(scheduled) ? formatRemaining(scheduled - now) : 'bientôt';
      setMessage('Le tirage commence dans');
      return;
    }

    wheelWrap.hidden = false;
    renderWheel();
    animateWheel();
    if (state.status === 'finished') {
      result.hidden = false;
      if (message) message.textContent = 'La roue a terminé son tour.';
      result.textContent = state.winnerName
        ? `Le gagnant du tirage est ${state.winnerName} ! Le résultat est également envoyé par e-mail.`
        : 'Le tirage est terminé. Aucun ticket ne participait au tirage.';
      return;
    }

    result.hidden = true;
    if (countdown) countdown.textContent = Number.isFinite(ends) ? formatRemaining(ends - now) : '10:00';
    setMessage('La roue tourne ! Elle s’arrêtera dans');
  };

  const poll = async () => {
    if (stoppedPolling || !endpoint) return;
    const requestStarted = Date.now();
    try {
      const response = await fetch(endpoint, {cache: 'no-store', headers: {'Accept': 'application/json'}});
      if (!response.ok) throw new Error('État du tirage indisponible');
      const nextState = await response.json();
      const responseReceived = Date.now();
      if (nextState.serverNowIso) {
        serverOffsetMs = Date.parse(nextState.serverNowIso) - (requestStarted + responseReceived) / 2;
      }
      state = nextState;
      paint();
      if (state.status === 'finished') {
        stoppedPolling = true;
        if (pollingInterval) window.clearInterval(pollingInterval);
      }
    } catch (_) {
      paint();
    }
  };

  paint();
  void poll();
  pollingInterval = window.setInterval(() => {
    paint();
    void poll();
  }, 2000);
})();
