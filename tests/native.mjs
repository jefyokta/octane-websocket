import WebSocket from "ws";
import assert from "node:assert/strict";
import { once } from "node:events";
import { setTimeout as pause } from "node:timers/promises";
const host = "127.0.0.1:19243";
const http = (path) =>
  fetch("http://" + host + path, { headers: { Accept: "application/json" } });
const deadline = setTimeout(() => process.exit(2), 18000);
async function client(id = 42) {
  const w = new WebSocket("ws://" + host + "/ws/app/app?protocol=7");
  const inbox = [];
  w.on("message", (raw) => {
    const { event, channel, data } = JSON.parse(raw);
    inbox.push({ event, channel, data: JSON.parse(data) });
  });
  const take = async (event) => {
    for (let i = 0; i < 100; i++) {
      const idx = inbox.findIndex((m) => m.event === event);
      if (idx >= 0) return inbox.splice(idx, 1)[0];
      await pause(10);
    }
    throw Error("missing " + event + " " + JSON.stringify(inbox.slice(0, 3)));
  };
  const { socket_id } = (await take("pusher:connection_established")).data;
  const send = (event, data = {}, channel) =>
    w.send(JSON.stringify({ event, data, channel }));
  const join = async (channel) => {
    const grant =
      channel === "test"
        ? {}
        : await (
            await fetch(
              "http://" +
                host +
                "/auth?socket_id=" +
                socket_id +
                "&channel_name=" +
                channel,
              { headers: { "X-Test-Id": String(id) } },
            )
          ).json();
    send("pusher:subscribe", { ...grant, channel });
    return (await take("pusher_internal:subscription_succeeded")).data;
  };
  return { w, take, send, join, inbox };
}
const room = "presence-room";
const a = await client(),
  b = await client(),
  c = await client(77);
await a.join("private-orders.42");
await a.join("test");
assert.equal((await a.join(room)).presence.count, 1);
assert.equal((await b.join(room)).presence.count, 1);
assert.equal((await c.join(room)).presence.count, 2);
assert.equal((await a.take("pusher_internal:member_added")).data.user_id, "77");
a.send("pusher:subscribe", { channel: "test" });
await http("/send/native");
assert.equal((await a.take("bench")).data.id, "native");
a.send("pusher:unsubscribe", { channel: "test" });
await http("/send/native2");
for (const [peer, event, data, channel] of [
  [a, "typing", {}, room],
  [a, "typing", { on: true }, "private-orders.42"],
  [b, "typing", { on: true }, "private-orders.42"],
  [c, "cancel-export", { id: 5 }, room],
  [a, "cancel-export", { id: 0 }, room],
]) {
  peer.send("client-" + event, data, channel);
  await peer.take("pusher:error");
}
a.send("client-typing", { on: true, user_id: "77" }, room);
assert.deepEqual((await b.take("client-typing")).data, {
  user_id: "42",
  data: { on: true },
});
a.send("client-cancel-export", { id: 8 }, room);
assert.equal((await a.take("order.updated")).data.order, "42-8");
assert.deepEqual(a.inbox, []);
assert.ok(!b.inbox.some((m) => m.event === "client-cancel-export"));
a.send("pusher:unsubscribe", { channel: room });
await pause(60);
assert.ok(!c.inbox.some((m) => m.event === "pusher_internal:member_removed"));
b.w.close();
assert.equal(
  (await c.take("pusher_internal:member_removed")).data.user_id,
  "42",
);
const revoked = once(a.w, "close");
await http("/revoke");
assert.equal((await revoked)[0], 4009);
for (const code of [1008, 1009]) {
  const d = await client();
  const close = once(d.w, "close");
  if (code === 1008) for (let i = 0; i < 121; i++) d.send("pusher:ping");
  else d.send("bad", "x".repeat(10241));
  assert.equal((await close)[0], code);
}
assert.equal((await http("/_octane/websocket/publish")).status, 403);
console.log(
  "PASS multiplex, presence, grants, whisper, handler, rollback, revoke, limits",
);
clearTimeout(deadline);
