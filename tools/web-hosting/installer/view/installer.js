'use strict';

const summary = document.querySelector('[data-error-summary]');
summary?.focus();

const accountForm = document.getElementById('account-form');
if (accountForm) {
  const backForm = document.getElementById('back-form');
  const content = document.getElementById('step-content');
  const installing = document.getElementById('installing');
  const activeStep = document.querySelector('.progress [aria-current="step"]');
  const installStep = document.querySelector('[data-install-step]');
  let submitting = false;

  function setInstalling(active) {
    content.hidden = active;
    installing.hidden = !active;
    if (activeStep === installStep) return;
    activeStep.classList.toggle('current', !active);
    activeStep.classList.toggle('done', active);
    activeStep.querySelector('.marker').textContent = active ? '✓' : '4';
    installStep.classList.toggle('current', active);
    const current = active ? installStep : activeStep;
    const previous = active ? activeStep : installStep;
    previous.removeAttribute('aria-current');
    current.setAttribute('aria-current', 'step');
  }

  accountForm.addEventListener('submit', event => {
    if (submitting) {
      event.preventDefault();
      return;
    }
    submitting = true;
    setInstalling(true);
    installing.querySelector('h1').focus();
  });
  backForm?.addEventListener('submit', event => {
    if (submitting) event.preventDefault();
  });
  window.addEventListener('pageshow', () => {
    if (!submitting) return;
    submitting = false;
    setInstalling(false);
  });
}
