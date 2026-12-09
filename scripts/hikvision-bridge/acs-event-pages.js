/**
 * Paginate Hikvision ISAPI AcsEvent until the device says the search is finished.
 *
 * searchID stays the same for every page of one search. Some firmware ignores
 * searchResultPosition when the id changes and keeps returning the first page.
 * totalMatches is not trusted on its own: firmware often sends 0 and only
 * responseStatusStrg MORE / OK.
 *
 * A mid-search HTTP error, a stuck cursor, or the safety ceiling is incomplete.
 * Callers must not report that range as successfully finished.
 */

const DEFAULT_PAGE_SIZE = 30;
const DEFAULT_SAFETY_PAGES = 20000;

function eventKey(ev) {
  return `${ev.serialNo ?? 'x'}|${ev.time || ev.dateTime || ''}|${ev.employeeNoString || ev.employeeNo || ''}`;
}

function newSearchId(major, minor) {
  return `hr-${major}-${minor}-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
}

/**
 * @param {(cond: object) => Promise<{ok?: boolean, status?: number, error?: string, rows?: object[], numOfMatches?: number, totalMatches?: number, responseStatus?: string}>} requestPage
 */
async function paginateAcsQuery(requestPage, options) {
  const {
    major,
    minor,
    startTime,
    endTime,
    pageSize = DEFAULT_PAGE_SIZE,
    safetyPages = DEFAULT_SAFETY_PAGES,
  } = options;
  const searchID = options.searchId || newSearchId(major, minor);
  const events = [];
  const seen = new Set();
  let position = 0;
  let gotRows = false;

  for (let page = 0; page < safetyPages; page += 1) {
    const res = await requestPage({
      searchID,
      searchResultPosition: position,
      maxResults: pageSize,
      major,
      minor,
      startTime,
      endTime,
      timeReverseOrder: false,
    });

    if (!res || res.ok === false) {
      const message = (res && res.error) || `HTTP ${res && res.status}`;
      if (!gotRows) {
        return { events, done: false, unsupported: true, incomplete: false, error: message, searchID };
      }
      return {
        events,
        done: false,
        unsupported: false,
        incomplete: true,
        error: `AcsEvent major=${major} minor=${minor} stopped at position ${position}: ${message}`,
        searchID,
      };
    }

    const rows = Array.isArray(res.rows) ? res.rows : [];
    let added = 0;
    for (const ev of rows) {
      if (!ev || typeof ev !== 'object') continue;
      const key = eventKey(ev);
      if (seen.has(key)) continue;
      seen.add(key);
      events.push(ev);
      added += 1;
    }
    if (rows.length) gotRows = true;

    const num = Number(res.numOfMatches || rows.length || 0);
    const total = Number(res.totalMatches || 0);
    const status = String(res.responseStatus || '').toUpperCase();

    if (status === 'NO MATCH' || rows.length === 0) {
      if (status === 'MORE') {
        return {
          events,
          done: false,
          incomplete: true,
          unsupported: false,
          error: `AcsEvent major=${major} minor=${minor} returned MORE with no rows at position ${position}`,
          searchID,
        };
      }
      return { events, done: true, incomplete: false, unsupported: false, error: null, searchID };
    }

    if (added === 0) {
      return {
        events,
        done: false,
        incomplete: true,
        unsupported: false,
        error: `AcsEvent major=${major} minor=${minor} repeated events at position ${position}; the rest of the range was not read`,
        searchID,
      };
    }

    const hasMore = status === 'MORE' || (total > 0 && position + num < total);
    if (!hasMore) {
      return { events, done: true, incomplete: false, unsupported: false, error: null, searchID };
    }

    position += Math.max(num, 1);
  }

  return {
    events,
    done: false,
    incomplete: true,
    unsupported: false,
    error: `AcsEvent major=${major} minor=${minor} still had more events after ${safetyPages} pages. The date range was not fully read.`,
    searchID,
  };
}

async function fetchAllAcsEvents({ requestPage, queries, startTime, endTime, pageSize, safetyPages }) {
  const byKey = new Map();
  const hardErrors = [];
  const unsupportedErrors = [];
  let incomplete = false;
  let anyCompleted = false;

  for (const q of queries) {
    const result = await paginateAcsQuery(requestPage, {
      major: q.major,
      minor: q.minor,
      startTime,
      endTime,
      pageSize,
      safetyPages,
    });
    for (const ev of result.events) {
      byKey.set(eventKey(ev), ev);
    }
    if (result.incomplete) {
      incomplete = true;
      if (result.error) hardErrors.push(result.error);
    } else if (result.done) {
      anyCompleted = true;
    } else if (result.unsupported && result.error) {
      unsupportedErrors.push(result.error);
    }
  }

  const events = Array.from(byKey.values()).sort((a, b) => {
    const ta = String(a.time || a.dateTime || '');
    const tb = String(b.time || b.dateTime || '');
    if (ta !== tb) return ta < tb ? -1 : 1;
    return Number(a.serialNo || 0) - Number(b.serialNo || 0);
  });

  if (!anyCompleted && !incomplete) {
    incomplete = true;
  }

  const errors = incomplete ? (hardErrors.length ? hardErrors : unsupportedErrors) : [];
  if (incomplete && !errors.length) {
    errors.push('Device did not return attendance events');
  }

  return { events, incomplete, errors };
}

module.exports = {
  paginateAcsQuery,
  fetchAllAcsEvents,
  DEFAULT_PAGE_SIZE,
  DEFAULT_SAFETY_PAGES,
  eventKey,
};
