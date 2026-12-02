'use strict';

document.addEventListener('DOMContentLoaded', () => {
    const companyForm = document.querySelector('[data-company-selection]');
    if (companyForm instanceof HTMLFormElement) {
        const search = companyForm.querySelector('[data-company-search]');
        const cards = Array.from(companyForm.querySelectorAll('[data-company-card]'));
        const empty = companyForm.querySelector('[data-company-empty]');
        const submit = companyForm.querySelector('[data-selection-submit]');
        const status = companyForm.querySelector('[data-auth-status]');

        const updateSelection = () => {
            const checked = companyForm.querySelector('input[name="company_id"]:checked');
            const hasVisibleCompany = cards.some((card) => !card.hidden);
            if (submit instanceof HTMLButtonElement) submit.disabled = !checked || !hasVisibleCompany;
            cards.forEach((card) => card.classList.toggle(
                'is-selected',
                card.querySelector('input[name="company_id"]')?.checked === true,
            ));
        };

        if (search instanceof HTMLInputElement) {
            search.addEventListener('input', () => {
                const query = search.value.trim().toLocaleLowerCase('es');
                cards.forEach((card) => {
                    card.hidden = !card.dataset.searchValue?.includes(query);
                    if (card.hidden) {
                        const radio = card.querySelector('input[name="company_id"]');
                        if (radio instanceof HTMLInputElement) radio.checked = false;
                    }
                });
                if (empty instanceof HTMLElement) {
                    empty.hidden = cards.length === 0 || cards.some((card) => !card.hidden);
                }
                updateSelection();
            });
        }

        companyForm.addEventListener('change', updateSelection);
        companyForm.addEventListener('submit', (event) => {
            if (!companyForm.querySelector('input[name="company_id"]:checked')) {
                event.preventDefault();
                if (status instanceof HTMLElement) status.textContent = 'Selecciona una empresa para continuar.';
                return;
            }
            if (submit instanceof HTMLButtonElement) {
                submit.disabled = true;
                submit.textContent = 'Validando empresa…';
            }
            if (status instanceof HTMLElement) status.textContent = 'Validando la empresa seleccionada…';
        });
        updateSelection();
    }

    document.querySelectorAll('[data-password-toggle]').forEach((toggle) => {
        if (!(toggle instanceof HTMLButtonElement)) return;
        toggle.addEventListener('click', () => {
            const input = document.querySelector(toggle.dataset.passwordToggle);
            if (!(input instanceof HTMLInputElement)) return;
            const reveal = input.type === 'password';
            input.type = reveal ? 'text' : 'password';
            toggle.setAttribute('aria-pressed', reveal ? 'true' : 'false');
            toggle.setAttribute('aria-label', reveal ? 'Ocultar contraseña' : 'Mostrar contraseña');
            toggle.innerHTML = reveal
                ? '<svg class="retail-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.7 10.7 0 0 1 12 5c6.5 0 10 7 10 7a15.7 15.7 0 0 1-3.1 3.9M6.2 6.2C3.5 8 2 12 2 12s3.5 7 10 7a10.7 10.7 0 0 0 4.1-.8"/></svg>'
                : '<svg class="retail-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6Z"/><circle cx="12" cy="12" r="3"/></svg>';
            input.focus();
        });
    });

    const authForm = document.querySelector('[data-auth-form]');
    if (authForm instanceof HTMLFormElement) {
        authForm.addEventListener('submit', () => {
            const status = authForm.querySelector('[data-auth-status]');
            const submit = authForm.querySelector('[data-login-submit]');
            if (submit instanceof HTMLButtonElement) {
                submit.disabled = true;
                submit.textContent = 'Verificando…';
            }
            if (status instanceof HTMLElement) status.textContent = 'Verificando credenciales. Espera un momento…';
        });
    }

    const success = document.querySelector('[data-success-redirect]');
    if (success instanceof HTMLElement) {
        const target = success.dataset.successRedirect;
        const delay = Number(success.dataset.redirectDelay || 1200);
        if (target && target.startsWith('/') && !target.startsWith('//')) {
            window.setTimeout(() => window.location.assign(target), delay);
        }
    }
});
