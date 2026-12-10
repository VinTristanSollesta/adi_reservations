(() => {
    const config = window.reservationConfig;
    const startDateInput = document.getElementById('start_date');
    const endDateInput = document.getElementById('end_date');
    const startInput = document.getElementById('start_time');
    const endInput = document.getElementById('end_time');
    const projectorSelect = document.getElementById('projector_id');
    const availabilityMessage = document.getElementById('availability-message');
    const calendarDays = document.getElementById('calendar-days');
    const monthLabel = document.getElementById('month-label');
    let visibleMonth = new Date(`${config.month}-01T12:00:00`);
    let reservations = {};
    let availabilityRequest = 0;

    const formatDate = (date) => {
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    };

    async function updateAvailability() {
        const requestId = ++availabilityRequest;
        projectorSelect.disabled = true;
        projectorSelect.innerHTML = '<option value="">Checking inventory…</option>';
        const startDate = startDateInput.value;
        const endDate = endDateInput.value;
        if (!startDate || !endDate) {
            availabilityMessage.textContent = 'Select a start and end date to check projector availability.';
            projectorSelect.innerHTML = '<option value="">Select dates and time</option>';
            return;
        }

        const params = new URLSearchParams({
            start_date: startDate,
            end_date: endDate,
            start: startInput.value,
            end: endInput.value
        });
        try {
            const response = await fetch(`api/availability.php?${params}`);
            const result = await response.json();
            if (requestId !== availabilityRequest) return;
            if (!response.ok) {
                throw new Error(result.message || 'Unable to check availability.');
            }

            const projectors = Array.isArray(result.projectors) ? result.projectors : [];
            projectorSelect.innerHTML = '';
            if (projectors.length === 0) {
                projectorSelect.innerHTML = '<option value="">No projectors available</option>';
                availabilityMessage.textContent = 'No projectors are available for this date range and time.';
                return;
            }

            projectorSelect.add(new Option('Choose a projector', ''));
            projectors.forEach((projector) => {
                projectorSelect.add(new Option(projector.label, String(projector.id)));
            });
            projectorSelect.disabled = false;
            availabilityMessage.textContent = `${projectors.length} projector${projectors.length === 1 ? '' : 's'} available for the full date range and time.`;
        } catch (error) {
            if (requestId !== availabilityRequest) return;
            projectorSelect.innerHTML = '<option value="">Availability unavailable</option>';
            availabilityMessage.textContent = error.message;
        }
    }

    async function renderCalendar() {
        const year = visibleMonth.getFullYear();
        const month = visibleMonth.getMonth();
        const monthKey = `${year}-${String(month + 1).padStart(2, '0')}`;
        monthLabel.textContent = visibleMonth.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });

        try {
            const response = await fetch(`api/calendar.php?month=${monthKey}`);
            const result = await response.json();
            if (!response.ok) {
                throw new Error(result.message || 'Unable to load calendar.');
            }
            reservations = result.days || {};
        } catch (error) {
            calendarDays.innerHTML = `<p class="calendar-error">${error.message}</p>`;
            return;
        }

        calendarDays.innerHTML = '';
        const firstDay = new Date(year, month, 1);
        const offset = (firstDay.getDay() + 6) % 7;
        const daysInMonth = new Date(year, month + 1, 0).getDate();

        for (let blank = 0; blank < offset; blank += 1) {
            const spacer = document.createElement('span');
            spacer.className = 'day-cell day-empty';
            spacer.setAttribute('aria-hidden', 'true');
            calendarDays.append(spacer);
        }

        for (let day = 1; day <= daysInMonth; day += 1) {
            const cellDate = new Date(year, month, day, 12);
            const dateKey = formatDate(cellDate);
            const items = reservations[dateKey] || [];
            const cell = document.createElement(dateKey >= config.minDate && config.isLoggedIn ? 'button' : 'div');
            cell.className = 'day-cell';
            if (dateKey === config.today) cell.classList.add('day-today');
            if (items.length) cell.classList.add('day-booked');
            if (dateKey < config.minDate) cell.classList.add('day-disabled');
            if (cellDate.getMonth() !== month) cell.classList.add('day-outside');
            if (cell.tagName === 'BUTTON') {
                cell.type = 'button';
                cell.addEventListener('click', () => {
                    startDateInput.value = dateKey;
                    endDateInput.value = dateKey;
                    updateAvailability();
                    startDateInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                });
            }

            const number = document.createElement('span');
            number.className = 'day-number';
            number.textContent = String(day);
            cell.append(number);
            if (items.length) {
                const totalReserved = items.reduce((sum, item) => sum + item.quantity, 0);
                const details = document.createElement('span');
                details.className = 'day-event';
                details.textContent = `${totalReserved} reserved`;
                cell.append(details);
                cell.title = items.map((item) =>
                    `${item.projector || `${item.quantity} projector${item.quantity === 1 ? '' : 's'}`} · ${item.start}–${item.end}`
                ).join('\n');
            }
            calendarDays.append(cell);
        }
    }

    if (startDateInput && endDateInput) {
        startDateInput.addEventListener('change', () => {
            endDateInput.min = startDateInput.value || config.minDate;
            if (endDateInput.value && endDateInput.value < startDateInput.value) {
                endDateInput.value = startDateInput.value;
            }
            updateAvailability();
        });
        endDateInput.addEventListener('change', updateAvailability);
        startInput.addEventListener('change', updateAvailability);
        endInput.addEventListener('change', updateAvailability);
    }
    document.querySelectorAll('.reservation-edit-form').forEach((form) => {
        const rangeStart = form.querySelector('input[name="start_date"]');
        const rangeEnd = form.querySelector('input[name="end_date"]');
        rangeStart.addEventListener('change', () => {
            rangeEnd.min = rangeStart.value || config.minDate;
            if (rangeEnd.value && rangeEnd.value < rangeStart.value) {
                rangeEnd.value = rangeStart.value;
            }
        });
    });
    document.getElementById('previous-month').addEventListener('click', () => {
        visibleMonth = new Date(visibleMonth.getFullYear(), visibleMonth.getMonth() - 1, 1, 12);
        renderCalendar();
    });
    document.getElementById('next-month').addEventListener('click', () => {
        visibleMonth = new Date(visibleMonth.getFullYear(), visibleMonth.getMonth() + 1, 1, 12);
        renderCalendar();
    });

    renderCalendar();
})();
