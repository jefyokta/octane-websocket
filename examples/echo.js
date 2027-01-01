import Echo from "laravel-echo";
import Pusher from "pusher-js";

const echo = new Echo({
  broadcaster: "pusher",
  Pusher,
  key: "app",
  cluster: "mt1",
  wsHost: location.hostname,
  wsPort: 8000,
  wssPort: 443,
  wsPath: "/ws",
  forceTLS: location.protocol === "https:",
  enabledTransports: ["ws", "wss"],
  disableStats: true,
  authEndpoint: "/broadcasting/auth",
  auth: {
    headers: {
      "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]').content,
    },
  },
});
echo.private("orders.42").listen(".order.updated", console.log);
