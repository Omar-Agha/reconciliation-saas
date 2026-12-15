"""Summarize actual auto_explain JSON for the deferred acceptance predicate."""

import argparse
from collections import defaultdict
import json
from pathlib import Path
import re
from statistics import median

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("postgres_log", type=Path)
args = parser.parse_args()
log = args.postgres_log.read_text()
decoder = json.JSONDecoder()
entry = re.compile(
    r'^([^\n]+) LOG: +duration: ([\d.]+) ms +plan:\n\s*'
    r'(?=\{\s*"Query Text": "\(SELECT count\(\*\) FROM reconciliation_match_participants)',
    re.M,
)
context = re.compile(r"\n[^\n]+ CONTEXT:[^\n]+(?:\n\t[^\n]*)*")


def nodes(plan):
    yield plan
    for child in plan.get("Plans", []):
        yield from nodes(child)


groups = defaultdict(list)
for match in entry.finditer(log):
    payload, end = decoder.raw_decode(log, match.end())
    trigger = context.match(log, end)
    if trigger is None or "require_reconciliation_financial_commit() line" not in trigger[0]:
        continue
    plan = payload["Plan"]
    audit, = [node for node in nodes(plan) if node.get("Relation Name") == "audit_events"]
    mode = "parameterized" if re.search(r"\$\d+", audit.get("Index Cond", "") + audit.get("Filter", "")) else "literal"
    groups[(audit["Node Type"], audit.get("Index Name"), mode)].append(
        (match[1], float(match[2]), audit["Actual Total Time"], audit.get("Rows Removed by Filter", 0),
         audit.get("Shared Hit Blocks", 0), audit.get("Shared Read Blocks", 0))
    )

if not groups:
    raise SystemExit("No nested deferred acceptance plans matched the supplied duration threshold")

for (node, index, mode), samples in groups.items():
    timestamps, predicate_ms, audit_ms, rejected, hits, reads = zip(*samples)
    print(json.dumps({
        "node": node, "index": index, "mode": mode, "calls_logged": len(samples),
        "first": timestamps[0], "last": timestamps[-1], "predicate_ms_sum": sum(predicate_ms),
        "audit_ms_sum": sum(audit_ms), "audit_ms_median": median(audit_ms),
        "audit_rows_filtered_median": median(rejected), "audit_rows_filtered_max": max(rejected),
        "audit_buffers_hit": sum(hits), "audit_buffers_read": sum(reads),
    }))
