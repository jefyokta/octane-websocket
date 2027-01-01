import Echo from "laravel-echo";
import Pusher from "pusher-js";
import { execFileSync } from "node:child_process";
import assert from "node:assert/strict";
import { setTimeout as pause } from "node:timers/promises";
const url = "http://127.0.0.1:19243";
const deadline = setTimeout(() => {
  console.error("Timed out");
  process.exit(1);
}, 13000);
const get = async (path, headers = {}) => {
  const r = await fetch(url + path, {
    headers: { Accept: "application/json", ...headers },
  });
  if (!r.ok) throw Error(r.status + " " + (await r.text()).slice(0, 230));
  return r.text();
};
const wait = async (check) => {
  for (let i = 0; i < 100; i++) {
    if (check()) return;
    await pause(20);
  }
  throw Error("event missing");
};
const client = () => {
  const pusher = new Pusher("app", {
    cluster: "mt1",
    forceTLS: false,
    wsHost: "127.0.0.1",
    wsPort: 19243,
    wsPath: "/ws",
    enabledTransports: ["ws"],
    disableStats: true,
    channelAuthorization: {
      customHandler: async (p, cb) => {
        try {
          cb(
            null,
            JSON.parse(
              await get(
                "/auth?socket_id=" +
                  p.socketId +
                  "&channel_name=" +
                  p.channelName,
              ),
            ),
          );
        } catch (e) {
          console.error(e);
          cb(e, null);
        }
      },
    },
  });
  pusher.connection.bind("error", (e) => console.error("connection", e));
  const echo = new Echo({
    broadcaster: "pusher",
    client: pusher,
    key: "app",
    cluster: "mt1",
  });
  const values = [];
  const channel = echo
    .private("orders.42")
    .listen(".order.updated", (data) => values.push(data.order));
  return { echo, values, channel };
};
const a = client(),
  b = client();
await wait(
  () => a.channel.subscription.subscribed && b.channel.subscription.subscribed,
);
console.log("Echo connected", a.echo.socketId(), b.echo.socketId());
await assert.rejects(
  get("/auth?socket_id=1.2&channel_name=private-orders.43"),
  /403/,
);
await get("/fire/one");
await wait(() => a.values.length && b.values.length);
await get("/fire/others?others=1", { "X-Socket-ID": a.echo.socketId() });
await wait(() => b.values.length === 2);
await get("/fire/job?queue=1");
for (const args of [["queue:work", "--once", "--tries=1"], ["test:publish"]]) {
  execFileSync("php", ["artisan", ...args], {
    cwd: process.env.FIXTURE || "clean",
    timeout: 5000,
    stdio: "inherit",
  });
}
await wait(() => a.values.length === 3);
assert.deepEqual(a.values, ["one", "job", "artisan"]);
assert.deepEqual(b.values, ["one", "others", "job", "artisan"]);
a.echo.disconnect();
b.echo.disconnect();
clearTimeout(deadline);
console.log("PASS private, deny, ShouldBroadcastNow, toOthers, queue, Artisan");
process.exit();
