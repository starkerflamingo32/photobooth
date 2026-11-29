#!/usr/bin/env python3
"""Run Python unit tests and write a JUnit XML report (FSD §17.2 unit tier).

  unittest_junit.py <start-dir> <report.xml>

Discovers tests as `python -m unittest discover -s <start-dir> -v` does, prints
the same verbose output, and writes one <testcase> per test with its source
`file`, so `test_plan.py record-junit` can map it to test plan IDs. Exit 1 when
a test failed or errored.
"""

import inspect
import sys
import time
import unittest
import xml.etree.ElementTree as ET


class JUnitResult(unittest.TextTestResult):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.cases = []
        self._start = 0.0

    def startTest(self, test):
        self._start = time.monotonic()
        super().startTest(test)

    def _case(self, test, kind=None, detail=""):
        method = getattr(test, test._testMethodName, None)
        try:
            source = inspect.getsourcefile(method) if method else ""
        except TypeError:
            source = ""
        self.cases.append(
            {
                "name": test._testMethodName,
                "classname": type(test).__qualname__,
                "file": source or "",
                "time": "%.3f" % (time.monotonic() - self._start),
                "kind": kind,
                "detail": detail,
            }
        )

    def addSuccess(self, test):
        super().addSuccess(test)
        self._case(test)

    def addFailure(self, test, err):
        super().addFailure(test, err)
        self._case(test, "failure", self._exc_info_to_string(err, test))

    def addError(self, test, err):
        super().addError(test, err)
        self._case(test, "error", self._exc_info_to_string(err, test))

    def addSkip(self, test, reason):
        super().addSkip(test, reason)
        self._case(test, "skipped", reason)


def main(start, report):
    suite = unittest.defaultTestLoader.discover(start)
    runner = unittest.TextTestRunner(verbosity=2, resultclass=JUnitResult)
    result = runner.run(suite)
    root = ET.Element(
        "testsuite",
        name=start,
        tests=str(result.testsRun),
        failures=str(len(result.failures)),
        errors=str(len(result.errors)),
        skipped=str(len(result.skipped)),
    )
    for c in result.cases:
        el = ET.SubElement(
            root,
            "testcase",
            name=c["name"],
            classname=c["classname"],
            file=c["file"],
            time=c["time"],
        )
        if c["kind"]:
            ET.SubElement(
                el,
                c["kind"],
                message=c["detail"].splitlines()[-1] if c["detail"] else "",
            ).text = c["detail"]
    ET.ElementTree(root).write(report, encoding="utf-8", xml_declaration=True)
    return 0 if result.wasSuccessful() else 1


if __name__ == "__main__":
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    sys.exit(main(sys.argv[1], sys.argv[2]))
