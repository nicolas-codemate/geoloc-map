import { fetchWithinDelay } from './fetch_within_delay.js';
import { OutdatedPageReason } from './map_refresh_answer.js';

export const PAGE_CHECK_TIMEOUT_MS = 10_000;

const MINUTE_MS = 60_000;
const LONGEST_DELAY_SINCE_PREVIOUS_RELOAD_MS = 15 * MINUTE_MS;
// Indexed by the number of reloads already done, the last one applies from then on
const MINIMUM_DELAYS_SINCE_PREVIOUS_RELOAD_MS = [0, MINUTE_MS, 5 * MINUTE_MS, LONGEST_DELAY_SINCE_PREVIOUS_RELOAD_MS];
// The refreshes of a map may be 1 s apart
const MINIMUM_DELAY_BETWEEN_PAGE_CHECKS_MS = 5_000;

const STORAGE_KEY_PREFIX = 'geoloc-map-reloads:';
const NO_RELOAD = Object.freeze({ count: 0, lastReloadAt: 0 });

export function readMapPageVersion(pageDocument) {
  const version = pageDocument.querySelector('meta[name="geoloc-map-version"]')?.getAttribute('content') ?? '';

  return version === '' ? null : version;
}

// Every version of the map page holds this component, and no error or maintenance page does
function holdsMap(pageDocument) {
  return pageDocument.querySelector('[data-live-name-value="MapLive"]') !== null;
}

// An iframe whose storage is blocked throws as soon as sessionStorage is read
function openWritableSessionStorage(pageWindow, storageKey) {
  try {
    const storage = pageWindow.sessionStorage;
    const writeTestKey = `${storageKey}:write-test`;
    storage.setItem(writeTestKey, '1');
    storage.removeItem(writeTestKey);

    return storage;
  } catch {
    return null;
  }
}

function parseReloads(storedReloads) {
  try {
    const { count, lastReloadAt } = JSON.parse(storedReloads);
    if (Number.isInteger(count) && count > 0 && Number.isFinite(lastReloadAt)) {
      return { count, lastReloadAt };
    }
  } catch {
    return NO_RELOAD;
  }

  return NO_RELOAD;
}

function readMapPageAnswer(response) {
  return response.status === 200 ? response.text() : null;
}

function isPageWorthLoading(outdatedPageReason, servedVersion, openPageVersion) {
  switch (outdatedPageReason) {
    case OutdatedPageReason.ANOTHER_VERSION:
      return servedVersion !== openPageVersion;
    case OutdatedPageReason.REFUSED_BY_SERVER:
    case OutdatedPageReason.FROZEN_COMPONENT:
      return true;
    default:
      throw new Error(`Unknown reason of an outdated page: "${outdatedPageReason}".`);
  }
}

export class OutdatedPageReloader {
  lastPageCheckAt = -Infinity;

  constructor(pageWindow, openPageVersion) {
    this.pageWindow = pageWindow;
    this.openPageVersion = openPageVersion;
    this.storageKey = `${STORAGE_KEY_PREFIX}${pageWindow.location.pathname}${pageWindow.location.search}`;
    this.storage = openWritableSessionStorage(pageWindow, this.storageKey);
    this.reloadsWithoutStorage = this.guessReloadsWithoutStorage();
  }

  async canReload(outdatedPageReason) {
    if (!this.isReloadDelayElapsed() || !this.isPageCheckDelayElapsed()) {
      return false;
    }

    const servedPage = await this.fetchServedPage();
    this.lastPageCheckAt = this.pageWindow.performance.now();

    return servedPage !== null && holdsMap(servedPage) && isPageWorthLoading(outdatedPageReason, readMapPageVersion(servedPage), this.openPageVersion);
  }

  reload() {
    this.saveReloads({ count: this.readReloads().count + 1, lastReloadAt: Date.now() });
    this.pageWindow.location.reload();
  }

  // A refresh accepted between two refusals must not bring back the reloads without a delay
  forgetOldReloads() {
    const { count, lastReloadAt } = this.readReloads();
    if (count === 0 || Date.now() - lastReloadAt < LONGEST_DELAY_SINCE_PREVIOUS_RELOAD_MS) {
      return;
    }

    this.reloadsWithoutStorage = NO_RELOAD;
    try {
      this.storage?.removeItem(this.storageKey);
    } catch {
      this.storage = null;
    }
  }

  isReloadDelayElapsed() {
    const { count, lastReloadAt } = this.readReloads();
    const lastDelayIndex = MINIMUM_DELAYS_SINCE_PREVIOUS_RELOAD_MS.length - 1;
    const minimumDelayMs = MINIMUM_DELAYS_SINCE_PREVIOUS_RELOAD_MS[Math.min(count, lastDelayIndex)];

    return Date.now() - lastReloadAt >= minimumDelayMs;
  }

  isPageCheckDelayElapsed() {
    return this.pageWindow.performance.now() - this.lastPageCheckAt >= MINIMUM_DELAY_BETWEEN_PAGE_CHECKS_MS;
  }

  async fetchServedPage() {
    try {
      const html = await fetchWithinDelay(this.pageWindow.location.href, { cache: 'no-store' }, PAGE_CHECK_TIMEOUT_MS, readMapPageAnswer);

      return html === null ? null : new DOMParser().parseFromString(html, 'text/html');
    } catch {
      return null;
    }
  }

  // Without storage, the only trace of the previous reloads is the way this page was loaded
  guessReloadsWithoutStorage() {
    const { performance } = this.pageWindow;
    const wasLoadedByReload = performance.getEntriesByType('navigation')[0]?.type === 'reload';
    if (!wasLoadedByReload) {
      return NO_RELOAD;
    }

    return { count: MINIMUM_DELAYS_SINCE_PREVIOUS_RELOAD_MS.length - 1, lastReloadAt: performance.timeOrigin };
  }

  readReloads() {
    const reloads = this.readSavedReloads();
    // The clock of the screen went back since: without this, the page would wait until the clock catches up
    if (reloads.lastReloadAt > Date.now()) {
      const correctedReloads = { ...reloads, lastReloadAt: Date.now() };
      this.saveReloads(correctedReloads);

      return correctedReloads;
    }

    return reloads;
  }

  readSavedReloads() {
    if (this.storage === null) {
      return this.reloadsWithoutStorage;
    }

    try {
      const storedReloads = this.storage.getItem(this.storageKey);

      return storedReloads === null ? NO_RELOAD : parseReloads(storedReloads);
    } catch {
      this.storage = null;

      return this.reloadsWithoutStorage;
    }
  }

  saveReloads(reloads) {
    this.reloadsWithoutStorage = reloads;
    try {
      this.storage?.setItem(this.storageKey, JSON.stringify(reloads));
    } catch {
      this.storage = null;
    }
  }
}
