# Interactive terminal (real PTY)

Replaces the "not a PTY" limit of the Phase 8 command terminal. No new service: it uses the queue,
Redis and Reverb Upentra already runs.

## Flow
1. Browser: `POST servers/{server}/terminal-sessions` (cols, rows) → a `terminal_sessions` row (starting)
   and a `RunTerminalSession` job on the `terminals` queue (long connection).
2. Browser subscribes to `private-terminal.{ulid}` (only the session's own user may), then sends `attach`.
3. Job: waits for `attach` (20 s), opens an SSH shell with a PTY (xterm-256color, the browser's size), then
   loops: drains input from Redis (`terminal:{ulid}:in`), writes it to the shell, reads output (50 ms),
   and broadcasts it (base64, ≤ 8 KB per message, in order) as `terminal.output`.
4. Input: `POST terminal-sessions/{ulid}/input` with keystrokes (batched by the browser), resize, or
   heartbeat. `DELETE terminal-sessions/{ulid}` closes it.

## Limits and safety
- `manage` permission on the server, server ready; 2 open sessions per user, 5 per server.
- Ends on: shell exit, user close, no heartbeat for 90 s (tab closed), no input for 30 min, 2 h maximum.
- Session start and end (with duration and reason) are in the activity log. Keystrokes are not recorded
  (they can contain passwords).
- Input per request ≤ 16 KB; only the session's owner can send input or receive output.

## Ops
- Horizon gets a `supervisor-terminals` (redis-long, queue `terminals`, timeout 2 h + margin); each open
  terminal holds one worker process, so `maxProcesses` caps concurrent terminals.
- Without a worker or Reverb the UI says so and offers the command mode (Phase 8) instead.

## Frontend
`@xterm/xterm` + `@xterm/addon-fit`: resize follows the panel, copy/paste via the browser, keystrokes batched
every 20 ms, heartbeat every 30 s.
