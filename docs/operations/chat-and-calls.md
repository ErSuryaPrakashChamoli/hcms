# Messages and calls: setting up the server (once)

After a normal deploy, on the server:

```
sudo bash deploy/calls-setup.sh
```

It installs the live line (instant messages and rings) and the call server (up to 300 people in a call, from any network), writes
their keys to `.env`, lets the website pass them on, opens this server's firewall, and checks the result. Every line under "Checks"
must say OK. Running it again is safe. `deploy.sh` restarts the live line from then on.

Then, in the firewall of the hosting provider (security group), open to everyone:

| Port | For |
|---|---|
| 50000–60000 udp | Sound |
| 3478 udp | The relay: strict home and mobile networks |
| 7881 tcp | Networks that block udp |

## When it asks for something

| | |
|---|---|
| The website is behind a CDN or load balancer | `--ip <this server's own public address>` |
| The server cannot reach github.com | Copy `livekit_1.14.1_linux_amd64.tar.gz` from LiveKit's releases to the server, `--file <path>` |
| nginx | It prints one `include` line to add to the site; add it, run the script again |
| APP_URL is not https | Browsers give the microphone to https addresses only |
| People use an address other than `APP_URL` | List the host names in `REVERB_ALLOWED_ORIGINS`, comma-separated, then `php artisan config:cache` |

The scheduler must be running (`docs/operations/deploy-commands.md`): it ends abandoned calls.

## Size

Measured on a developer machine, 200 people in one call with 12 speaking: about 1.5 processor cores and 0.6 GB of memory.
Outgoing traffic grows with people × speakers: about 0.04 Mbit/s for each listener and speaker (200 people, 3 speaking: some 25 Mbit/s).

## Checking

1. A message appears on the other computer within a second. Later than that: `journalctl -u humiq-live`.
2. A call on the office network connects. If not: `journalctl -u humiq-calls`.
3. A call with somebody on mobile data connects. If not: the ports above at the hosting provider.

## Good to know

- HumIQ must be open in a browser tab to ring; the tab may be in the background. Ringing a closed browser would need the push services of Google, Apple or Mozilla.
- People allow the microphone (first call) and notifications ("Turn on notifications" in Messages) once per browser.
- A network that lets nothing but websites through (some banks and government offices) cannot connect to calls; messages work.
- Without the script calls still work on one network, up to 12 people, and rings come some seconds later.
