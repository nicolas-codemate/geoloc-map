import { OutdatedPageReason, describeRefreshAnswer } from './map_refresh_answer.js';
import { REFRESH_TIMEOUT_MS } from './map_refresh_backend.js';

// Indexed by the number of consecutive failures minus one, the last one applies from then on
const DELAYS_AFTER_FAILURE_MS = [5_000, 10_000, 20_000, 30_000];
const RANDOM_PART_OF_DELAY = 0.2;
const CONSECUTIVE_FAILURES_BEFORE_NOTICE = 2;
const FROZEN_COMPONENT_MARGIN_MS = 10_000;

// Screens cut off together must not all come back at the same instant
export function computeDelayAfterFailureMs(consecutiveFailures) {
  const lastDelayIndex = DELAYS_AFTER_FAILURE_MS.length - 1;
  const delayMs = DELAYS_AFTER_FAILURE_MS[Math.min(consecutiveFailures - 1, lastDelayIndex)];
  const randomFactor = 1 - RANDOM_PART_OF_DELAY + 2 * RANDOM_PART_OF_DELAY * Math.random();

  return Math.round(delayMs * randomFactor);
}

export class PositionsRefreshLoop {
  isStopped = false;
  timeoutId = null;
  consecutiveFailures = 0;
  lastUpdateAt = null;

  constructor({ requestRefresh, readRefreshIntervalMs, openPageVersion, connectionNotice, outdatedPageReloader }) {
    this.requestRefresh = requestRefresh;
    this.readRefreshIntervalMs = readRefreshIntervalMs;
    this.openPageVersion = openPageVersion;
    this.connectionNotice = connectionNotice;
    this.outdatedPageReloader = outdatedPageReloader;
  }

  start({ isWaitingForFirstPositions }) {
    this.connectionNotice.hide();

    if (isWaitingForFirstPositions) {
      this.refreshThenScheduleNext();
      return;
    }

    this.lastUpdateAt = new Date();
    this.scheduleNextRefresh();
  }

  stop() {
    this.isStopped = true;
    clearTimeout(this.timeoutId);
  }

  // Counted from the end of the previous refresh, so a refresh slower than the interval is never queued behind it
  scheduleNextRefresh() {
    this.timeoutId = setTimeout(() => this.refreshThenScheduleNext(), this.computeDelayBeforeNextRefreshMs());
  }

  async refreshThenScheduleNext() {
    const { hasNewPositions, outdatedPageReason } = await this.refreshOrGiveUp();
    if (this.isStopped) {
      return;
    }

    if (hasNewPositions) {
      this.recordSuccess();
    } else {
      this.recordFailure();
    }

    if (outdatedPageReason !== null) {
      await this.reloadPageWhenPossible(outdatedPageReason);
    } else if (hasNewPositions) {
      this.outdatedPageReloader.forgetOldReloads();
    }

    if (!this.isStopped) {
      this.scheduleNextRefresh();
    }
  }

  /**
   * An exception inside Live Component leaves its promise pending for ever, and the component sends nothing any more.
   */
  refreshOrGiveUp() {
    return new Promise((resolve) => {
      const giveUp = () => resolve({ hasNewPositions: false, outdatedPageReason: OutdatedPageReason.FROZEN_COMPONENT });

      // Two timers in a row: after a sleep of the computer, the abandoned request still has the margin to end normally
      let giveUpTimeoutId = setTimeout(() => {
        giveUpTimeoutId = setTimeout(giveUp, FROZEN_COMPONENT_MARGIN_MS);
        this.timeoutId = giveUpTimeoutId;
      }, REFRESH_TIMEOUT_MS);
      this.timeoutId = giveUpTimeoutId;

      this.requestRefresh().then((backendResponse) => {
        clearTimeout(giveUpTimeoutId);
        resolve(describeRefreshAnswer(backendResponse.response, this.openPageVersion));
      });
    });
  }

  recordSuccess() {
    this.consecutiveFailures = 0;
    this.lastUpdateAt = new Date();
    this.connectionNotice.hide();
  }

  recordFailure() {
    this.consecutiveFailures += 1;
    if (this.consecutiveFailures >= CONSECUTIVE_FAILURES_BEFORE_NOTICE) {
      this.connectionNotice.show(this.lastUpdateAt);
    }
  }

  async reloadPageWhenPossible(outdatedPageReason) {
    const canReload = await this.outdatedPageReloader.canReload(outdatedPageReason);
    if (canReload && !this.isStopped) {
      this.outdatedPageReloader.reload();
    }
  }

  computeDelayBeforeNextRefreshMs() {
    if (this.consecutiveFailures > 0) {
      return computeDelayAfterFailureMs(this.consecutiveFailures);
    }

    return this.readUsableRefreshIntervalMs();
  }

  // The answer of another version may no longer hold this value, and a timer without a delay would flood the server
  readUsableRefreshIntervalMs() {
    const longestDelayMs = DELAYS_AFTER_FAILURE_MS[DELAYS_AFTER_FAILURE_MS.length - 1];
    try {
      const refreshIntervalMs = this.readRefreshIntervalMs();

      return Number.isInteger(refreshIntervalMs) && refreshIntervalMs > 0 ? refreshIntervalMs : longestDelayMs;
    } catch {
      return longestDelayMs;
    }
  }
}
