import { fetchWithinDelay } from './fetch_within_delay.js';
import { LIVE_COMPONENT_CONTENT_TYPE, MAP_PAGE_VERSION_HEADER, REFUSED_MAP_PAGE_HEADER } from './map_refresh_answer.js';

// A server whose name server does not answer still gives the positions it knows, after about 24 s
export const REFRESH_TIMEOUT_MS = 30_000;

const MAP_COMPONENT_NAME = 'MapLive';
const LIVE_REDIRECT_HEADER = 'X-Live-Redirect';

function hasSingleLiveRoot(html) {
  const template = document.createElement('template');
  template.innerHTML = html;

  return template.content.childElementCount === 1 && template.content.firstElementChild.matches('[data-controller~="live"]');
}

// A server older than the version header refuses the values of the page with a bare 400, e.g. after a rollback
function isPageRefused(status, receivedHeaders) {
  return receivedHeaders.has(LIVE_REDIRECT_HEADER) || (status === 400 && !receivedHeaders.has(MAP_PAGE_VERSION_HEADER));
}

function createFailedAnswer(status = null, receivedHeaders = new Headers()) {
  const headers = new Headers({ 'Content-Type': 'text/plain' });
  const answeringVersion = receivedHeaders.get(MAP_PAGE_VERSION_HEADER);
  if (answeringVersion !== null) {
    headers.set(MAP_PAGE_VERSION_HEADER, answeringVersion);
  }
  if (isPageRefused(status, receivedHeaders)) {
    headers.set(REFUSED_MAP_PAGE_HEADER, '1');
  }

  return new Response(null, { status: 503, headers });
}

async function readRefreshAnswer(response) {
  const isLiveComponentAnswer = response.ok && (response.headers.get('Content-Type')?.includes(LIVE_COMPONENT_CONTENT_TYPE) ?? false);
  // Live Component follows the Location header, even without X-Live-Redirect
  const isRedirect = response.headers.has(LIVE_REDIRECT_HEADER) || response.headers.has('Location');
  if (!isLiveComponentAnswer || isRedirect) {
    return createFailedAnswer(response.status, response.headers);
  }

  const body = await response.arrayBuffer();
  if (!hasSingleLiveRoot(new TextDecoder().decode(body))) {
    return createFailedAnswer(response.status, response.headers);
  }

  return new Response(body, { status: response.status, headers: response.headers });
}

async function fetchRefreshAnswer(requestBuilder, requestParts) {
  try {
    const { url, fetchOptions } = requestBuilder.buildRequest(...requestParts);

    return await fetchWithinDelay(url, fetchOptions, REFRESH_TIMEOUT_MS, readRefreshAnswer);
  } catch {
    return createFailedAnswer();
  }
}

class MapRefreshRequest {
  isResolved = false;

  constructor(answerPromise, actionNames, updatedModels) {
    this.actions = actionNames;
    this.updatedModels = updatedModels;
    this.promise = answerPromise.then((answer) => {
      this.isResolved = true;

      return answer;
    });
  }

  containsOneOfActions(targetedActions) {
    return this.actions.some((action) => targetedActions.includes(action));
  }

  areAnyModelsUpdated(targetedModels) {
    return this.updatedModels.some((model) => targetedModels.includes(model));
  }
}

/**
 * Live Component never sends another request after one that was rejected: the request of a map always ends with an answer.
 */
class MapRefreshBackend {
  constructor(requestBuilder) {
    this.requestBuilder = requestBuilder;
  }

  makeRequest(props, actions, updated, children, updatedPropsFromParent, files) {
    return new MapRefreshRequest(
      fetchRefreshAnswer(this.requestBuilder, [props, actions, updated, children, updatedPropsFromParent, files]),
      actions.map((action) => action.name),
      Object.keys(updated),
    );
  }
}

export function installMapRefreshBackend(LiveController) {
  const createDefaultBackend = LiveController.backendFactory;

  LiveController.backendFactory = (liveController) => {
    const defaultBackend = createDefaultBackend(liveController);
    if (liveController.nameValue !== MAP_COMPONENT_NAME) {
      return defaultBackend;
    }

    return new MapRefreshBackend(defaultBackend.requestBuilder);
  };
}
