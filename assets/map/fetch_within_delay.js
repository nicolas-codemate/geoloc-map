/**
 * Fetches, then gives the response to `readAnswer`: both together last `maximumDurationMs` at most, otherwise the promise is rejected.
 */
export async function fetchWithinDelay(url, fetchOptions, maximumDurationMs, readAnswer) {
  const abortController = new AbortController();
  const timeoutId = setTimeout(() => abortController.abort(), maximumDurationMs);

  try {
    const response = await fetch(url, { ...fetchOptions, signal: abortController.signal });

    return await readAnswer(response);
  } finally {
    clearTimeout(timeoutId);
    // Closes the connection of a body that was not read to its end
    abortController.abort();
  }
}
