# Phase 8: server tools (file manager, terminal, PHP, Docker)

Gap report §9, §10, §13. One page per server: `/servers/{server}/tools?tab=files|terminal|php|docker`.

## File manager
- Roots: `/home/upentra` (read/write), `/etc/nginx`, `/etc/supervisor`, `/var/log` (read-only; Upentra
  regenerates nginx/supervisor files, so edits there would be lost or break things).
- Every path is resolved on the server with `readlink -f` and must stay inside a root (no `..` or symlink escape).
- List (1,000 entries), view/edit text files up to 1 MB (binary files are download-only), download up to
  20 MB, upload up to 10 MB, new file, new folder, rename/move inside a writable root, delete (folders need an
  explicit recursive flag; roots and app folders themselves can't be deleted). New files are owned by `upentra`.
- `manage` permission for everything (files include `.env` secrets); every change is audited.

## Terminal
- A command terminal: runs one command at a time as root over SSH, keeps the working directory between
  commands, history (↑/↓), 120 s timeout, 256 KB output cap, every command audited. `manage` only.
- **Not a PTY**: full-screen programs (vim, top, interactive prompts) don't work. A real PTY needs a long-lived
  SSH relay (queue worker or websocket service) plus a terminal emulator (xterm.js, a new npm dependency); left
  as a decision for the user.

## PHP (8.4, as provisioned)
- Shows PHP version, loaded extensions, and the effective FPM values of memory_limit, upload_max_filesize,
  post_max_size, max_execution_time, max_input_time, max_input_vars.
- Saves those settings into `/etc/php/8.4/{fpm,cli}/conf.d/99-upentra.ini`, validated, then `php-fpm8.4 -t`;
  on failure the previous file is restored; on success FPM reloads.
- Installs extensions from an allowlist (apt `php8.4-<ext>`) as a recorded server task in the queue.

## Docker
- Containers (state, image, ports, created), images, volumes, `docker system df`.
- Start / stop / restart a container (`operate`), remove a stopped container, prune dangling images or build
  cache (`manage`), container log tail. IDs/names are validated before use.

## Not in this phase
Interactive PTY terminal, other PHP versions (nginx/FPM sockets are 8.4-specific), Docker image pulls/compose edits.
