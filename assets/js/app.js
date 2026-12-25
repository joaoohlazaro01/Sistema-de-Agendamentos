const serviceSelect = document.querySelector("#service-select");
const dateSelect = document.querySelector("#date-select");
const timeSelect = document.querySelector("#time-select");
const calendar = document.querySelector("#booking-calendar");
const calendarDays = document.querySelector("#calendar-days");
const calendarMonth = document.querySelector("#calendar-month");
const calendarStatus = document.querySelector("#calendar-status");
const slotList = document.querySelector("#slot-list");
const slotStatus = document.querySelector("#slot-status");

function localDateString(date) {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
}

if (calendar && dateSelect && timeSelect) {
  const minimumDate = new Date(`${calendar.dataset.min}T00:00:00`);
  const maximumDate = new Date(`${calendar.dataset.max}T00:00:00`);
  const postedDate = dateSelect.value;
  let selectedDate = /^\d{4}-\d{2}-\d{2}$/.test(postedDate) ? postedDate : "";
  let displayedMonth = selectedDate
    ? new Date(`${selectedDate}T00:00:00`)
    : new Date(minimumDate.getFullYear(), minimumDate.getMonth(), 1);
  let slotsRequest = 0;

  function renderCalendar() {
    calendarMonth.textContent = displayedMonth.toLocaleDateString("pt-BR", {
      month: "long",
      year: "numeric",
    });
    calendarDays.replaceChildren();

    const firstDay = new Date(displayedMonth.getFullYear(), displayedMonth.getMonth(), 1);
    const daysInMonth = new Date(displayedMonth.getFullYear(), displayedMonth.getMonth() + 1, 0).getDate();
    const mondayOffset = (firstDay.getDay() + 6) % 7;
    for (let blank = 0; blank < mondayOffset; blank += 1) {
      const spacer = document.createElement("span");
      spacer.className = "calendar-spacer";
      spacer.setAttribute("aria-hidden", "true");
      calendarDays.append(spacer);
    }

    for (let number = 1; number <= daysInMonth; number += 1) {
      const date = new Date(displayedMonth.getFullYear(), displayedMonth.getMonth(), number);
      const dateValue = localDateString(date);
      const dayButton = document.createElement("button");
      dayButton.type = "button";
      dayButton.className = "calendar-day";
      dayButton.textContent = String(number);
      dayButton.setAttribute("aria-label", date.toLocaleDateString("pt-BR", {
        weekday: "long",
        day: "numeric",
        month: "long",
      }));
      dayButton.setAttribute("aria-pressed", String(dateValue === selectedDate));
      dayButton.disabled = date < minimumDate || date > maximumDate;
      if (dateValue === selectedDate) dayButton.classList.add("selected");
      dayButton.addEventListener("click", () => {
        selectedDate = dateValue;
        dateSelect.value = dateValue;
        timeSelect.value = "";
        renderCalendar();
        loadAvailableSlots();
      });
      calendarDays.append(dayButton);
    }

    const previousMonth = new Date(displayedMonth.getFullYear(), displayedMonth.getMonth() - 1, 1);
    const nextMonth = new Date(displayedMonth.getFullYear(), displayedMonth.getMonth() + 1, 1);
    calendar.querySelector('[data-month="-1"]').disabled =
      previousMonth.getFullYear() < minimumDate.getFullYear() ||
      (previousMonth.getFullYear() === minimumDate.getFullYear() && previousMonth.getMonth() < minimumDate.getMonth());
    calendar.querySelector('[data-month="1"]').disabled =
      nextMonth.getFullYear() > maximumDate.getFullYear() ||
      (nextMonth.getFullYear() === maximumDate.getFullYear() && nextMonth.getMonth() > maximumDate.getMonth());
  }

  async function loadAvailableSlots() {
    const requestId = ++slotsRequest;
    slotList.replaceChildren();
    timeSelect.value = "";

    if (!selectedDate) {
      slotStatus.textContent = "Clique em uma data para consultar os horários.";
      calendarStatus.textContent = "Selecione um serviço e depois clique no dia desejado.";
      return;
    }

    const dateLabel = new Date(`${selectedDate}T00:00:00`).toLocaleDateString("pt-BR", {
      weekday: "long",
      day: "numeric",
      month: "long",
    });
    calendarStatus.textContent = `Data selecionada: ${dateLabel}.`;
    if (!serviceSelect?.value) {
      slotStatus.textContent = "Escolha o serviço para ver os horários disponíveis.";
      return;
    }

    slotStatus.textContent = "Buscando horários disponíveis...";
    try {
      const response = await fetch(`index.php?action=slots&service=${encodeURIComponent(serviceSelect.value)}&date=${encodeURIComponent(selectedDate)}`, {
        headers: { Accept: "application/json" },
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || "Não foi possível consultar os horários.");
      if (requestId !== slotsRequest) return;

      if (!result.slots.length) {
        slotStatus.textContent = "Não há horários disponíveis nesta data.";
        return;
      }

      result.slots.forEach((slot) => {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "slot-button";
        button.textContent = slot;
        button.setAttribute("aria-pressed", "false");
        button.addEventListener("click", () => {
          timeSelect.value = slot;
          slotList.querySelectorAll(".slot-button").forEach((item) => {
            const isSelected = item === button;
            item.classList.toggle("selected", isSelected);
            item.setAttribute("aria-pressed", String(isSelected));
          });
          slotStatus.textContent = `Horário selecionado: ${slot}.`;
        });
        slotList.append(button);
      });
      slotStatus.textContent = "Clique em um horário para selecioná-lo.";
    } catch (error) {
      if (requestId !== slotsRequest) return;
      slotStatus.textContent = "Erro ao carregar os horários. Tente novamente.";
      console.error(error);
    }
  }

  calendar.querySelectorAll("[data-month]").forEach((button) => {
    button.addEventListener("click", () => {
      displayedMonth.setMonth(displayedMonth.getMonth() + Number(button.dataset.month));
      renderCalendar();
    });
  });

  serviceSelect?.addEventListener("change", loadAvailableSlots);
  document.querySelector("#booking-form")?.addEventListener("submit", (event) => {
    if (!selectedDate || !timeSelect.value) {
      event.preventDefault();
      calendarStatus.textContent = selectedDate
        ? "Selecione um dos horários disponíveis antes de confirmar."
        : "Selecione uma data antes de confirmar o agendamento.";
      calendar.querySelector(".calendar-day:not(:disabled)")?.focus();
    }
  });

  renderCalendar();
  if (selectedDate) loadAvailableSlots();
}

document.querySelectorAll("[data-tab]").forEach((tab) => {
  tab.addEventListener("click", () => {
    document.querySelectorAll("[data-tab]").forEach((item) => item.classList.toggle("active", item === tab));
    document.querySelectorAll(".tab-panel").forEach((panel) => {
      panel.classList.toggle("active", panel.id === `tab-${tab.dataset.tab}`);
    });
    document.querySelectorAll("[data-nav-tab]").forEach((item) => {
      item.classList.toggle("active", item.dataset.navTab === tab.dataset.tab);
    });
  });
});

document.querySelectorAll("[data-nav-tab]").forEach((link) => {
  link.addEventListener("click", () => {
    document.querySelector(`[data-tab="${link.dataset.navTab}"]`)?.click();
  });
});
