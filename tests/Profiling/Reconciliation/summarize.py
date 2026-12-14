"""Combine the Phase 4.5-style worker events and application's stage checkpoints."""
from collections import Counter, defaultdict
from datetime import datetime
import json
import math
from pathlib import Path
import statistics
import sys


def quantiles(sequence):
    ordered = sorted(sequence)
    if not ordered:
        return None
    return [round(value, 3) for value in (
        statistics.median(ordered), ordered[math.ceil(0.95 * len(ordered)) - 1], ordered[-1],
    )]


def stamp(text):
    date, _, suffix = text.partition(".")
    if not suffix:
        return datetime.fromisoformat(text).timestamp()
    position = suffix.find("+")
    if position < 0:
        position = suffix.find("-")
    if position < 0:
        position = len(suffix)
    return datetime.fromisoformat(date + "." + suffix[:position].ljust(6, "0") + suffix[position:]).timestamp()


file = Path(sys.argv[1])
result = json.loads(file.read_text())
run_id = result["fixture"]["run"]
worker = []
for line in file.with_name("worker.jsonl").open():
    event = json.loads(line)
    if event["run"] == run_id:
        worker.append(event)
application_log = Path(sys.argv[2]) if len(sys.argv) > 2 else file.with_name("application.log")
pages = []
for line in application_log.open():
    _, sep, data = line.partition("reconciliation.page_committed ")
    if sep:
        entry, _ = json.JSONDecoder().raw_decode(data)
        if entry["run_id"] == run_id:
            pages.append(entry)
commits = [entry for entry in worker if entry["event"] == "commit"]
starts = [entry for entry in worker if entry["event"] == "start"]
stops = [entry for entry in worker if entry["event"] == "stop"]
if len(commits) != len(pages) or len(starts) != len(stops):
    raise ValueError((len(commits), len(pages), len(starts), len(stops)))

stage_pages = defaultdict(list)
for page, transaction in zip(pages, commits):
    stage_pages[page["stage"]].append((page, transaction))
active = sum(entry["elapsed_ms"] for entry in stops) / 1000
stage_time = sum(entry["duration_ms"] for entry in pages) / 1000
admitted = stamp(result["final"]["admitted_at"])
labels = defaultdict(list)
counts = Counter()
report = {
    "run": run_id,
    "admission_wall_seconds": commits[-1]["unix"] - admitted,
    "services_to_terminal_seconds": commits[-1]["unix"] - result["services_started"],
    "admission_to_first_dequeue_seconds": starts[0]["unix"] - admitted,
    "services_to_first_push_seconds": starts[0]["push"] - result["services_started"],
    "first_queue_seconds": starts[0]["unix"] - starts[0]["push"],
    "subsequent_queue_ms": quantiles([(entry["unix"] - entry["push"]) * 1000 for entry in starts[1:]]),
    "inter_slice_ms": quantiles([(start["unix"] - stop["unix"]) * 1000 for start, stop in zip(starts[1:], stops)]),
    "stage_boundary_ms": {
        next_page["stage"]: round((after["unix"] - before["unix"]) * 1000 - after["elapsed_ms"], 3)
        for page, next_page, before, after in zip(pages, pages[1:], commits, commits[1:])
        if page["stage"] != next_page["stage"]
    },
    "deliveries": len(starts),
    "active_seconds": active,
    "throughput_records_per_second": 2 * result["fixture"]["size"] / active,
    "orchestration_seconds": active - stage_time,
    "peak_php_mib": max(entry["php_bytes"] for entry in stops) / 2**20,
    "peak_rss_mib": max(entry["rss_bytes"] for entry in stops) / 2**20,
    "transaction_seconds": sum(entry["elapsed_ms"] for entry in commits) / 1000,
    "transaction_ms": quantiles([entry["elapsed_ms"] for entry in commits]),
    "pg_database_growth_bytes": result["after"]["database_bytes"] - result["before"]["database_bytes"],
    "relation_deltas_bytes": {
        name: [after - before for after, before in zip(sizes, result["before"]["relations"][name])]
        for name, sizes in result["after"]["relations"].items()
    },
    "cluster_wal_bytes": result["wal_bytes"],
    "stages": {},
}
for stage, entries in stage_pages.items():
    statements = [len(tx["queries"]) for _, tx in entries]
    counts[stage] = sum(statements)
    queries = defaultdict(list)
    held = defaultdict(list)
    for _, tx in entries:
        for kind, elapsed in tx["queries"]:
            labels[kind].append(elapsed)
            queries[kind].append(elapsed)
        for kind, elapsed in tx.get("held_ms", {}).items():
            held[kind].append(elapsed)
    report["stages"][stage] = {
        "pages": len(entries),
        "seconds": sum(page["duration_ms"] for page, _ in entries) / 1000,
        "transaction_ms": quantiles([tx["elapsed_ms"] for _, tx in entries]),
        "commit_tail_ms": quantiles([tx["tail_ms"] for _, tx in entries]),
        "lock_result_to_commit_ms": {kind: quantiles(values) for kind, values in held.items()},
        "client_sql": sum(statements),
        "client_sql_per_page": quantiles(statements),
        "query_groups": {kind: [len(values), round(sum(values), 3), quantiles(values)] for kind, values in queries.items()},
    }
report["page_sql_total"] = counts.total() if hasattr(counts, "total") else sum(counts.values())
print(json.dumps(report, indent=2))
