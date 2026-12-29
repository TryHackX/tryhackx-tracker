"""The list of faults (tests/run.py --faults) still fits the code it breaks.  python tests/faults_test.py"""
import json
import os

import _lib
from _lib import check

with open(os.path.join(_lib.ROOT, "tests", "faults.json"), encoding="utf-8") as f:
    faults = json.load(f)
check("the list is read and every fault has a name of its own", len(faults) > 100 and len({x["id"] for x in faults}) == len(faults), len(faults))
texts, lost = {}, []
for fault in faults:
    if fault["file"] not in texts:
        path = os.path.join(_lib.ROOT, fault["file"])
        texts[fault["file"]] = open(path, encoding="utf-8", newline="").read().replace("\r\n", "\n") if os.path.isfile(path) else ""
    if texts[fault["file"]].count(fault["old"]) != 1 or fault["old"] == fault["new"]:
        lost.append(fault["id"])
check("each names a text that is in its file exactly once: when the code changes, change the list with it", not lost, lost)
missing = sorted({t for fault in faults for t in fault["tests"] if not os.path.isfile(os.path.join(_lib.ROOT, "tests", t))})
check("each names tests that exist", not missing and all(fault["tests"] for fault in faults), missing)
_lib.finish()
