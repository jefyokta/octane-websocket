// Minimal browser example. On reconnect request a fresh grant for the new socket ID.
const channel = "private-orders.42";
const url = new URL("/ws/app/app?protocol=7", location.href);
url.protocol = location.protocol === "https:" ? "wss:" : "ws:";
const socket = new WebSocket(url);
const send = (event, data) => socket.send(JSON.stringify({ event, data }));
let timer;
socket.onmessage = async ({ data: raw }) => {
  const frame = JSON.parse(raw);
  const data = JSON.parse(frame.data);
  if (frame.event === "pusher:connection_established") {
    timer = setInterval(
      () => send("pusher:ping", {}),
      data.activity_timeout * 1000,
    );
    const response = await fetch("/broadcasting/auth", {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        Accept: "application/json",
        "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]')
          .content,
      },
      body: JSON.stringify({
        socket_id: data.socket_id,
        channel_name: channel,
      }),
    });
    if (!response.ok) return socket.close();
    send("pusher:subscribe", { channel, ...(await response.json()) });
  } else if (frame.event === "order.updated" && frame.channel === channel) {
    console.log(data);
  } else if (frame.event === "pusher:error") {
    console.error(data);
  }
};
socket.onclose = () => clearInterval(timer);
