#!/usr/bin/env python3
"""Sync plane/backlog.json into a Plane project. Idempotent: matches existing items by name."""

import argparse
import html
import json
import os
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

BACKLOG = Path(__file__).with_name("backlog.json")
REPO_URL = os.environ.get("GATEKIN_REPO_URL", "")


class Plane:
    def __init__(self, base, workspace, key, dry_run):
        self.base = base.rstrip("/") + f"/api/v1/workspaces/{workspace}"
        self.root = base.rstrip("/") + "/api/v1"
        self.key = key
        self.dry_run = dry_run

    def call(self, method, url, body=None):
        if self.dry_run and method != "GET":
            print(f"  [dry-run] {method} {url} {json.dumps(body)[:120]}")
            return {"id": f"dry-{abs(hash(json.dumps(body)))}"}
        data = json.dumps(body).encode() if body is not None else None
        req = urllib.request.Request(url, data=data, method=method)
        req.add_header("X-API-Key", self.key)
        req.add_header("Content-Type", "application/json")
        for attempt in range(6):
            try:
                with urllib.request.urlopen(req, timeout=30) as res:
                    raw = res.read()
                    return json.loads(raw) if raw else {}
            except urllib.error.HTTPError as err:
                if err.code == 429 and attempt < 5:
                    time.sleep(int(err.headers.get("Retry-After", "5")))
                    continue
                raise SystemExit(f"{method} {url} failed: {err.code} {err.read().decode()[:400]}")
        raise SystemExit(f"{method} {url} kept hitting the rate limit")

    def list(self, path):
        items, cursor = [], None
        while True:
            sep = "&" if "?" in path else "?"
            url = f"{self.base}{path}{sep}per_page=100" + (f"&cursor={cursor}" if cursor else "")
            page = self.call("GET", url)
            if isinstance(page, list):
                return page
            items += page.get("results", [])
            if not page.get("next_page_results"):
                return items
            cursor = page.get("next_cursor")


def describe(item):
    parts = [f"<p>{html.escape(item['story'])}</p>", "<h3>Acceptance criteria</h3>", '<ul data-type="taskList">']
    parts += [f'<li data-type="taskItem" data-checked="false"><p>{html.escape(a)}</p></li>' for a in item["acceptance"]]
    parts.append("</ul>")
    if item.get("doc"):
        link = f"{REPO_URL}/blob/main/{item['doc']}" if REPO_URL else item["doc"]
        parts.append(f'<p>Reference: <a href="{html.escape(link)}">{html.escape(item["doc"])}</a></p>')
    return "".join(parts)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()

    key = os.environ.get("PLANE_API_KEY")
    if not key:
        raise SystemExit("Set PLANE_API_KEY (Plane > Profile settings > Personal access tokens).")
    plane = Plane(
        os.environ.get("PLANE_BASE_URL", "https://api.plane.so"),
        os.environ.get("PLANE_WORKSPACE", "codebumble"),
        key,
        args.dry_run,
    )
    backlog = json.loads(BACKLOG.read_text())
    identifier = os.environ.get("PLANE_PROJECT", backlog["project"])

    project = next((p for p in plane.list("/projects/") if p.get("identifier") == identifier), None)
    if not project:
        raise SystemExit(f"Project with identifier {identifier} not found in workspace.")
    pid = project["id"]
    p = f"/projects/{pid}"
    print(f"Project {project['name']} ({pid})")

    me = plane.call("GET", f"{plane.root}/users/me/")

    labels = {l["name"]: l["id"] for l in plane.list(f"{p}/labels/")}
    for name in backlog["labels"]:
        if name not in labels:
            labels[name] = plane.call("POST", f"{plane.base}{p}/labels/", {"name": name})["id"]
            print(f"+ label {name}")

    modules = {m["name"]: m["id"] for m in plane.list(f"{p}/modules/")}
    module_ids = {}
    for m in backlog["modules"]:
        if m["name"] not in modules:
            modules[m["name"]] = plane.call("POST", f"{plane.base}{p}/modules/", {"name": m["name"], "description": m["description"]})["id"]
            print(f"+ module {m['name']}")
        module_ids[m["key"]] = modules[m["name"]]

    cycles = {c["name"]: c["id"] for c in plane.list(f"{p}/cycles/")}
    cycle_ids = {}
    for c in backlog["cycles"]:
        if c["name"] not in cycles:
            body = {k: c[k] for k in ("name", "description", "start_date", "end_date")}
            body.update({"project_id": pid, "owned_by": me.get("id")})
            cycles[c["name"]] = plane.call("POST", f"{plane.base}{p}/cycles/", body)["id"]
            print(f"+ cycle {c['name']}")
        cycle_ids[c["key"]] = cycles[c["name"]]

    existing = {i["name"]: i["id"] for i in plane.list(f"{p}/work-items/")}
    by_module, by_cycle = {}, {}
    for item in backlog["work_items"]:
        wid = existing.get(item["title"])
        body = {
            "name": item["title"],
            "description_html": describe(item),
            "priority": item["priority"],
            "labels": [labels[l] for l in item["labels"]],
        }
        if wid:
            plane.call("PATCH", f"{plane.base}{p}/work-items/{wid}/", body)
            print(f"~ {item['title']}")
        else:
            wid = plane.call("POST", f"{plane.base}{p}/work-items/", body)["id"]
            print(f"+ {item['title']}")
        by_module.setdefault(module_ids[item["module"]], []).append(wid)
        if item["cycle"]:
            by_cycle.setdefault(cycle_ids[item["cycle"]], []).append(wid)

    for mid, ids in by_module.items():
        plane.call("POST", f"{plane.base}{p}/modules/{mid}/module-issues/", {"issues": ids})
    for cid, ids in by_cycle.items():
        plane.call("POST", f"{plane.base}{p}/cycles/{cid}/cycle-issues/", {"issues": ids})
    print(f"Done: {len(backlog['work_items'])} work items, {len(module_ids)} modules, {len(cycle_ids)} cycles.")


if __name__ == "__main__":
    sys.exit(main())
