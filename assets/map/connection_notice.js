function formatHourInFrench(date) {
  const minutes = date.getMinutes();
  const minutesSuffix = minutes === 0 ? '' : String(minutes).padStart(2, '0');

  return `${date.getHours()}h${minutesSuffix}`;
}

function formatDayInFrench(date) {
  const day = String(date.getDate()).padStart(2, '0');
  const month = String(date.getMonth() + 1).padStart(2, '0');

  return `${day}/${month}`;
}

export function describeLostConnection(lastUpdateAt, now) {
  if (lastUpdateAt === null) {
    return 'Connexion perdue. Positions pas encore reçues.';
  }

  const isUpdatedToday = lastUpdateAt.toDateString() === now.toDateString();
  const day = isUpdatedToday ? '' : `le ${formatDayInFrench(lastUpdateAt)} `;

  return `Connexion perdue. Dernière mise à jour des positions ${day}à ${formatHourInFrench(lastUpdateAt)}.`;
}

export class ConnectionNotice {
  constructor(element) {
    this.element = element;
  }

  show(lastUpdateAt) {
    const text = describeLostConnection(lastUpdateAt, new Date());
    this.element.hidden = false;
    // A screen reader reads the notice again each time its text is written
    if (this.element.textContent !== text) {
      this.element.textContent = text;
    }
  }

  hide() {
    this.element.hidden = true;
    this.element.textContent = '';
  }
}
