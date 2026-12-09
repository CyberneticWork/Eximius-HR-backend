const test = require('node:test');
const assert = require('node:assert/strict');
const { fetchAllAcsEvents, paginateAcsQuery } = require('./acs-event-pages');

function monthEvents() {
  const events = [];
  let serial = 1;
  for (let day = 1; day <= 30; day += 1) {
    const date = `2026-12-${String(day).padStart(2, '0')}`;
    for (const time of ['08:00:00', '17:00:00']) {
      events.push({
        serialNo: serial,
        time: `${date}T${time}+05:30`,
        employeeNoString: '1001',
        minor: 38,
        major: 5,
      });
      serial += 1;
    }
  }
  return events;
}

function pager(all, { failAtPage = null, repeat = false, totalMode = 'zero' } = {}) {
  const calls = [];
  const requestPage = async (cond) => {
    calls.push({ ...cond });
    if (cond.minor !== 38) {
      return { ok: true, rows: [], numOfMatches: 0, totalMatches: 0, responseStatus: 'NO MATCH' };
    }
    const pageIndex = calls.filter((c) => c.minor === 38).length - 1;
    if (failAtPage !== null && pageIndex === failAtPage) {
      return { ok: false, status: 500, error: 'HTTP 500' };
    }
    const size = cond.maxResults;
    const position = repeat && pageIndex > 0 ? 0 : cond.searchResultPosition;
    const rows = all.slice(position, position + size);
    const more = position + rows.length < all.length;
    return {
      ok: true,
      rows,
      numOfMatches: rows.length,
      totalMatches: totalMode === 'full' ? all.length : 0,
      responseStatus: totalMode === 'full' ? 'OK' : (rows.length && (repeat || more) ? 'MORE' : 'OK'),
    };
  };
  return { requestPage, calls };
}

const range = {
  startTime: '2026-12-01T00:00:00+05:30',
  endTime: '2026-12-30T23:59:59+05:30',
  pageSize: 30,
};

test('full month with totalMatches 0 and MORE returns every day', async () => {
  const { requestPage, calls } = pager(monthEvents());
  const result = await fetchAllAcsEvents({
    requestPage,
    queries: [
      { major: 5, minor: 38 },
      { major: 5, minor: 75 },
    ],
    ...range,
  });

  assert.equal(result.incomplete, false);
  assert.deepEqual(result.errors, []);
  assert.equal(result.events.length, 60);
  const days = new Set(result.events.map((event) => String(event.time).slice(0, 10)));
  assert.equal(days.size, 30);

  const fingerprintPages = calls.filter((call) => call.minor === 38);
  assert.ok(fingerprintPages.length > 1, 'a month must take more than one page');
  assert.equal(new Set(fingerprintPages.map((call) => call.searchID)).size, 1);
  assert.equal(fingerprintPages[0].searchResultPosition, 0);
  assert.equal(fingerprintPages[1].searchResultPosition, 30);
  assert.equal(fingerprintPages[0].timeReverseOrder, false);
});

test('accurate totalMatches also pages the whole month', async () => {
  const { requestPage } = pager(monthEvents(), { totalMode: 'full' });
  const result = await fetchAllAcsEvents({
    requestPage,
    queries: [{ major: 5, minor: 38 }],
    ...range,
  });
  assert.equal(result.incomplete, false);
  assert.equal(new Set(result.events.map((event) => String(event.time).slice(0, 10))).size, 30);
});

test('HTTP error after the first page is an incomplete read', async () => {
  const { requestPage } = pager(monthEvents(), { failAtPage: 1 });
  const result = await fetchAllAcsEvents({
    requestPage,
    queries: [{ major: 5, minor: 38 }],
    ...range,
  });
  assert.equal(result.incomplete, true);
  assert.equal(result.events.length, 30);
  assert.match(result.errors[0], /HTTP 500/);
});

test('safety ceiling fails instead of silently truncating', async () => {
  const { requestPage } = pager(monthEvents());
  const result = await fetchAllAcsEvents({
    requestPage,
    queries: [{ major: 5, minor: 38 }],
    ...range,
    safetyPages: 1,
  });
  assert.equal(result.incomplete, true);
  assert.match(result.errors[0], /not fully read/);
  assert.ok(result.events.length < 60);
});

test('a repeated page stops instead of looping to the safety ceiling', async () => {
  const { requestPage, calls } = pager(monthEvents(), { repeat: true });
  const result = await paginateAcsQuery(requestPage, {
    major: 5,
    minor: 38,
    ...range,
    safetyPages: 50,
  });
  assert.equal(result.incomplete, true);
  assert.match(result.error, /repeated/);
  assert.equal(calls.length, 2);
});

test('a first-page failure on an unused minor does not fail a finished fingerprint read', async () => {
  const { requestPage } = pager(monthEvents());
  const result = await fetchAllAcsEvents({
    requestPage: async (cond) => {
      if (cond.minor === 75) return { ok: false, status: 400, error: 'HTTP 400' };
      return requestPage(cond);
    },
    queries: [
      { major: 5, minor: 38 },
      { major: 5, minor: 75 },
    ],
    ...range,
  });
  assert.equal(result.incomplete, false);
  assert.equal(result.events.length, 60);
});
