'use strict';

document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-password-toggle]');
    if (!button) return;
    const input = document.querySelector(button.dataset.passwordToggle);
    if (!input) return;
    const visible = input.type === 'text';
    input.type = visible ? 'password' : 'text';
    button.textContent = visible ? 'Mostrar' : 'Ocultar';
});

document.addEventListener('submit', (event) => {
    const form = event.target;
    const message = form instanceof HTMLFormElement ? form.dataset.confirm : '';

    if (message && !window.confirm(message)) {
        event.preventDefault();
    }
});

document.addEventListener('DOMContentLoaded', () => {
    const weekdayNames = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];

    document.querySelectorAll('[data-weekday-picker]').forEach((picker) => {
        const form = picker.closest('form');
        const hidden = form && form.querySelector('[data-weekday-json]');
        if (!hidden) return;

        const sync = () => {
            const options = Array.from(picker.querySelectorAll('[data-weekday-option]'));
            options.forEach((input) => input.closest('.weekday-option').classList.toggle('is-selected', input.checked));
            const days = options.filter((input) => input.checked)
                .map((input) => Number(input.value))
                .sort((left, right) => left - right);
            hidden.value = JSON.stringify(days);
        };
        sync();
        picker.addEventListener('change', sync);
    });

    document.querySelectorAll('[data-exception-calendar]').forEach((calendar) => {
        const form = calendar.closest('form');
        const hidden = form && form.querySelector('[data-exception-json]');
        const monthInput = calendar.querySelector('[data-calendar-month]');
        const weekHeader = calendar.querySelector('[data-calendar-weekdays]');
        const daysGrid = calendar.querySelector('[data-calendar-days]');
        const selectionNote = calendar.querySelector('[data-calendar-selection-note]');
        const weekStartInput = form && form.querySelector('[data-week-start-day]');
        if (!hidden || !monthInput || !weekHeader || !daysGrid || !selectionNote) return;

        let selectedDates = new Set();
        let invalidSelection = false;
        try {
            const parsed = JSON.parse(hidden.value);
            if (!Array.isArray(parsed) || parsed.some((date) => typeof date !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(date))) {
                throw new Error('invalid date list');
            }
            selectedDates = new Set(parsed);
        } catch {
            invalidSelection = true;
            selectionNote.textContent = 'No se pudieron leer las fechas guardadas. Selecciona una fecha para actualizar la lista.';
            selectionNote.classList.add('is-error');
        }

        const now = new Date();
        const firstSelectedDate = Array.from(selectedDates).sort()[0];
        monthInput.value = firstSelectedDate
            ? firstSelectedDate.slice(0, 7)
            : `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;

        const selectedDateList = document.createElement('ul');
        selectedDateList.className = 'calendar-selected-dates';
        selectedDateList.setAttribute('aria-label', 'Fechas especiales seleccionadas');
        calendar.appendChild(selectedDateList);

        const writeSelection = () => {
            const values = Array.from(selectedDates).sort();
            if (!invalidSelection) {
                hidden.value = JSON.stringify(values);
                selectionNote.textContent = values.length
                    ? `${values.length} fecha${values.length === 1 ? '' : 's'} especial${values.length === 1 ? '' : 'es'} seleccionada${values.length === 1 ? '' : 's'}.`
                    : 'No hay fechas especiales seleccionadas.';
                selectionNote.classList.remove('is-error');
            }
            selectedDateList.replaceChildren();
            values.forEach((value) => {
                const item = document.createElement('li');
                const label = document.createElement('span');
                label.textContent = value;
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'calendar-date-remove';
                remove.textContent = 'Quitar';
                remove.setAttribute('aria-label', `Quitar fecha ${value}`);
                remove.dataset.removeExceptionDate = value;
                item.append(label, remove);
                selectedDateList.appendChild(item);
            });
        };

        const renderCalendar = () => {
            const [year, month] = monthInput.value.split('-').map(Number);
            if (!year || !month) return;
            const startDay = Number(weekStartInput ? weekStartInput.value : 1);
            weekHeader.replaceChildren();
            for (let offset = 0; offset < 7; offset += 1) {
                const day = document.createElement('span');
                day.textContent = weekdayNames[(startDay + offset) % 7];
                weekHeader.appendChild(day);
            }

            daysGrid.replaceChildren();
            const firstDayOffset = (new Date(year, month - 1, 1).getDay() - startDay + 7) % 7;
            const daysInMonth = new Date(year, month, 0).getDate();
            for (let index = 0; index < firstDayOffset; index += 1) {
                const empty = document.createElement('span');
                empty.className = 'calendar-day is-empty';
                empty.setAttribute('aria-hidden', 'true');
                daysGrid.appendChild(empty);
            }
            for (let dayNumber = 1; dayNumber <= daysInMonth; dayNumber += 1) {
                const date = `${year}-${String(month).padStart(2, '0')}-${String(dayNumber).padStart(2, '0')}`;
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'calendar-day';
                button.textContent = String(dayNumber);
                button.dataset.exceptionDate = date;
                button.setAttribute('aria-pressed', selectedDates.has(date) ? 'true' : 'false');
                if (selectedDates.has(date)) button.classList.add('is-selected');
                daysGrid.appendChild(button);
            }
        };

        calendar.addEventListener('click', (event) => {
            const dateButton = event.target.closest('[data-exception-date]');
            if (dateButton) {
                const date = dateButton.dataset.exceptionDate;
                if (selectedDates.has(date)) selectedDates.delete(date);
                else selectedDates.add(date);
                invalidSelection = false;
                writeSelection();
                renderCalendar();
                return;
            }
            const removeButton = event.target.closest('[data-remove-exception-date]');
            if (removeButton) {
                selectedDates.delete(removeButton.dataset.removeExceptionDate);
                invalidSelection = false;
                writeSelection();
                renderCalendar();
                return;
            }
            const changeMonth = event.target.closest('[data-calendar-prev], [data-calendar-next]');
            if (changeMonth) {
                const monthDelta = changeMonth.hasAttribute('data-calendar-prev') ? -1 : 1;
                const [year, month] = monthInput.value.split('-').map(Number);
                const nextMonth = new Date(year, month - 1 + monthDelta, 1);
                monthInput.value = `${nextMonth.getFullYear()}-${String(nextMonth.getMonth() + 1).padStart(2, '0')}`;
                renderCalendar();
            }
        });
        monthInput.addEventListener('change', renderCalendar);
        if (weekStartInput) weekStartInput.addEventListener('change', renderCalendar);
        renderCalendar();
        writeSelection();
    });
});

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-workflow-builder]').forEach((builder) => {
        const stepList = builder.querySelector('[data-workflow-steps]');
        const template = builder.querySelector('[data-workflow-step-template]');
        if (!stepList || !(template instanceof HTMLTemplateElement)) return;

        const updateSteps = () => {
            const cards = Array.from(stepList.querySelectorAll('[data-workflow-step]'));
            cards.forEach((card, index) => {
                const title = card.querySelector('[data-workflow-step-title]');
                const type = card.querySelector('[data-workflow-step-type]');
                const approverField = card.querySelector('[data-workflow-approvers]');
                const approverSelect = card.querySelector('[data-workflow-approver-select]');
                const remove = card.querySelector('[data-workflow-remove]');
                if (title) title.textContent = `Paso ${index + 1}`;
                card.querySelectorAll('[name]').forEach((input) => {
                    input.name = input.name.replace(/^steps\[[^\]]+\]/, `steps[${index}]`);
                });
                if (approverField && type) {
                    const needsApproval = type.value === 'APPROVAL';
                    approverField.hidden = !needsApproval;
                    if (approverSelect) {
                        approverSelect.disabled = !needsApproval;
                        approverSelect.required = needsApproval;
                    }
                }
                if (remove) remove.disabled = cards.length <= 1;
            });
        };

        builder.addEventListener('click', (event) => {
            const target = event.target instanceof Element ? event.target : null;
            if (!target) return;
            if (target.closest('[data-workflow-add]')) {
                stepList.appendChild(template.content.cloneNode(true));
                updateSteps();
                const lastName = stepList.querySelector('[data-workflow-step]:last-child input[name$="[name]"]');
                if (lastName) lastName.focus();
                return;
            }
            const remove = target.closest('[data-workflow-remove]');
            if (remove) {
                const card = remove.closest('[data-workflow-step]');
                if (card && stepList.querySelectorAll('[data-workflow-step]').length > 1) {
                    card.remove();
                    updateSteps();
                }
            }
        });
        builder.addEventListener('change', (event) => {
            const target = event.target instanceof Element ? event.target : null;
            if (target && target.matches('[data-workflow-step-type]')) updateSteps();
        });
        updateSteps();
    });
});

// Selección rápida de apartados para el informe integral en PDF.
document.addEventListener('click', (event) => {
    const selectAll = event.target.closest('[data-report-select-all]');
    const clearAll = event.target.closest('[data-report-clear]');
    if (!selectAll && !clearAll) return;
    const form = event.target.closest('.company-report-form') || document.querySelector('.company-report-form');
    if (!form) return;
    form.querySelectorAll('input[name="sections[]"]').forEach((checkbox) => {
        checkbox.checked = Boolean(selectAll);
    });
});

document.addEventListener('click', (event) => {
    const printButton = event.target.closest('[data-qr-print]');
    if (printButton) window.print();
});

