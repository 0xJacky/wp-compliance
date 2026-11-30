#!/usr/bin/env python3
"""Bounded WordPress CLI process pool; all settings and admission checks live in the plugin."""
import argparse, json, signal, subprocess, time
from urllib.parse import urlsplit


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--php", required=True)
    parser.add_argument("--wp", required=True)
    parser.add_argument("--path", required=True)
    args = parser.parse_args()
    command = [args.php, args.wp, "--path=" + args.path, "--skip-themes"]
    stopping = False

    def stop(_signal, _frame):
        nonlocal stopping
        stopping = True

    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)
    processes = {}
    next_start = {}
    config = None
    refresh_at = 0
    last_error = 0
    try:
        while not stopping:
            now = time.monotonic()
            if now >= refresh_at:
                try:
                    result = subprocess.run(
                        command
                        + ["compliance", "worker-config", "--heartbeat", "--quiet"],
                        capture_output=True,
                        text=True,
                        timeout=20,
                        check=True,
                    )
                    config = json.loads(result.stdout.strip().splitlines()[-1])
                    if not (
                        1 <= int(config["parallelism"]) <= 6
                        and 1 <= int(config["interval"]) <= 60
                    ):
                        raise ValueError("invalid settings")
                    site = urlsplit(config["site_url"])
                    if (
                        site.scheme not in ("http", "https")
                        or not site.hostname
                        or site.username
                        or site.password
                    ):
                        raise ValueError("invalid site URL")
                    refresh_at = now + min(5, int(config["interval"]))
                except (subprocess.SubprocessError, ValueError, KeyError, IndexError):
                    config = None
                    refresh_at = now + 5
                    if now - last_error >= 30:
                        print(
                            "Queue configuration unavailable; new batches paused.",
                            flush=True,
                        )
                        last_error = now
            now = time.monotonic()
            for slot, (process, started) in list(processes.items()):
                if process.poll() is not None:
                    next_start[slot] = now + (int(config["interval"]) if config else 5)
                    print(
                        "worker_slot=%d exit=%d duration_seconds=%.1f"
                        % (slot, process.returncode, now - started),
                        flush=True,
                    )
                    del processes[slot]
                elif now - started > 240:
                    process.kill()
                    process.wait()
                    next_start[slot] = now + 5
                    print(
                        "worker_slot=%d exceeded time limit; terminated." % slot,
                        flush=True,
                    )
                    del processes[slot]
            if (
                config
                and config["active"]
                and not config["paused"]
                and int(config["ready"]) > 0
            ):
                for slot in range(1, int(config["parallelism"]) + 1):
                    if slot not in processes and now >= next_start.get(slot, 0):
                        process = subprocess.Popen(
                            command
                            + [
                                "--url=" + config["site_url"],
                                "compliance",
                                "work",
                                "--slot=" + str(slot),
                                "--quiet",
                            ],
                            stdin=subprocess.DEVNULL,
                            stdout=subprocess.DEVNULL,
                            stderr=subprocess.DEVNULL,
                        )
                        processes[slot] = (process, now)
                        print(
                            "worker_slot=%d started pid=%d" % (slot, process.pid),
                            flush=True,
                        )
            time.sleep(0.25)
    finally:
        # Stop dispatching immediately; allow in-flight requests to finish before shutdown.
        deadline = time.monotonic() + 75
        while (
            any(process.poll() is None for process, _ in processes.values())
            and time.monotonic() < deadline
        ):
            time.sleep(0.25)
        for process, _ in processes.values():
            if process.poll() is None:
                process.terminate()
        for process, _ in processes.values():
            try:
                process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                process.kill()
                process.wait()


if __name__ == "__main__":
    main()
