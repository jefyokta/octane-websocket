import WebSocket from "ws";
import { setTimeout as pause } from "node:timers/promises";
import assert from "node:assert/strict";
const root = "127.0.0.1:19243";
const get = async (path) => {
  const r = await fetch("http://" + root + path, {
    headers: { Connection: "close", Accept: "application/json" },
  });
  assert.equal(r.status, 200);
  return r.json();
};
const stats = async () => {
  const map = new Map();
  for (let i = 0; i < 10 && map.size < 2; i++) {
    for (const x of await Promise.all(
      Array.from({ length: 8 }, () => get("/stats")),
    ))
      map.set(x.pid, x);
  }
  return [...map.values()];
};
const q = (a) => {
  a.sort((a, b) => a - b);
  return [0.5, 0.95, 0.99].map((f) => +a[Math.floor(a.length * f)]?.toFixed(2));
};
const clients = new Set(),
  starts = new Map(),
  seen = new Set();
let delivered = [],
  duplicates = 0,
  unexpected = 0,
  closed = 0,
  handshakes = [];
const open = async (i) =>
  new Promise((ok, fail) => {
    let t = performance.now(),
      joined = 0;
    const w = new WebSocket("ws://" + root + "/ws/app/app?protocol=7");
    const timeout = setTimeout(() => fail(Error("handshake timeout")), 6000);
    w.on("error", fail);
    w.on("close", () => {
      clients.delete(w);
      if (!w.expected) closed++;
    });
    const send = (event, data) => w.send(JSON.stringify({ event, data }));
    w.on("message", (raw) => {
      const { event, data, channel } = JSON.parse(raw);
      if (event === "pusher:connection_established") {
        handshakes.push(performance.now() - t);
        for (const name of ["test", "second"])
          send("pusher:subscribe", { channel: name });
      } else if (event === "pusher_internal:subscription_succeeded") {
        if (++joined === 2) {
          clearTimeout(timeout);
          clients.add(w);
          ok();
        }
      } else if (event === "bench" && channel === "test") {
        const id = JSON.parse(data).id;
        if (!starts.has(id)) unexpected++;
        else if (seen.has(i + "-" + id)) duplicates++;
        else {
          seen.add(i + "-" + id);
          delivered.push(performance.now() - starts.get(id));
        }
      } else if (event !== "pusher:pong") unexpected++;
    });
  });
let index = 0;
async function fill(n) {
  while (clients.size < n) {
    await Promise.all(
      Array.from({ length: Math.min(n - clients.size, 40) }, () =>
        open(++index),
      ),
    );
    await pause(30);
  }
}
function reduce(n) {
  for (const w of [...clients].slice(0, n)) {
    w.expected = true;
    w.close();
  }
}
for (const n of [100, 500, 1000, 2000]) {
  handshakes = [];
  await fill(n);
  const warm = Number(process.env.WARM || 3),
    seconds = Number(process.env.STABLE || 10);
  const timer = setInterval(() => {
    for (const w of clients) w.send('{"event":"pusher:ping","data":{}}');
  }, 20000);
  await pause(warm * 1000);
  const start = performance.now(),
    before = await stats();
  for (let r = 0; r < 3; r++) {
    delivered = [];
    seen.clear();
    starts.clear();
    const http = [],
      load = [],
      rounds = Math.max(50, Math.floor(seconds * 5));
    for (let i = 0; i < rounds; i++) {
      const id = n + "-" + r + "-" + i;
      const t = performance.now();
      starts.set(id, t);
      await Promise.all([
        get("/send/" + id).then(() => http.push(performance.now() - t)),
        get("/stats").then(() => load.push(performance.now() - t)),
      ]);
      await pause(
        Math.max(0, (seconds * 1000) / rounds - (performance.now() - t)),
      );
    }
    await pause(200);
    console.log(
      JSON.stringify({
        n,
        r,
        rounds,
        handshake: q(handshakes),
        delivery: q(delivered),
        http: q(http),
        parallel: q(load),
        received: delivered.length,
        duplicates,
        unexpected,
        closed,
        workers: await stats(),
      }),
    );
    assert.equal(delivered.length, n * rounds);
    assert.equal(duplicates + unexpected + closed, 0);
    reduce(n / 10);
    await pause(200);
    await fill(n);
  }
  clearInterval(timer);
  reduce(n);
  await pause(800);
  const after = await stats();
  console.log(
    JSON.stringify({
      n,
      before,
      after,
      seconds: (performance.now() - start) / 1000,
    }),
  );
  assert.equal(after.length, 2);
  assert.ok(after.every((x) => !x.connections && !x.subscriptions));
}
