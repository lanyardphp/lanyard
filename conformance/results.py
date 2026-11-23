"""
The results of every plan a conformance suite run exported (run-test-plan.py
--export-dir), and the REVIEW half of the baseline: a module may end in REVIEW
only when the reviews file lists it, and every module the file lists has to
end in REVIEW. Expected failures and skips are run-test-plan.py's own files.
With the bridge's log next to them (bridge.log), each module conformance/rp/bridge.ts
drove also shows whether the relying party signed someone in, which the suite
can't see.

Usage: python3 -I conformance/results.py conformance/expected-reviews.json <export dir>
"""
import fnmatch
import json
import re
import sys
import zipfile
from collections import Counter
from pathlib import Path

RESULTS = ('PASSED', 'WARNING', 'REVIEW', 'SKIPPED', 'FAILED')

# conformance/rp/bridge.ts's line for each test it drove: "<test id> <test name>, the app: <outcome>".
APP_OUTCOME = re.compile(r'^(?P<test_id>\S+) \S+, the app: (?P<outcome>.+)$')


def result(module):
    """A module that never finished has no result yet."""
    return module.get('result') or 'UNKNOWN'


def exported_plans(export_dir):
    """Each exported plan's modules (the suite's testInfo), in the order they ran."""
    plans = []
    for path in Path(export_dir).glob('*.zip'):
        with zipfile.ZipFile(path) as archive:
            logs = [json.loads(archive.read(name)) for name in archive.namelist() if name.endswith('.json')]
        plans.append(sorted((log['testInfo'] for log in logs), key=lambda module: module['started']))

    return sorted(plans, key=lambda modules: modules[0]['started'])


def app_outcomes(export_dir):
    """What the relying party showed in each test the rp bridge drove, by test ID: signed in, or not and why."""
    log = Path(export_dir) / 'bridge.log'
    if not log.exists():
        return {}
    matches = (APP_OUTCOME.match(line) for line in log.read_text().splitlines())

    return {match['test_id']: match['outcome'] for match in matches if match}


def print_plan(modules, outcomes):
    counts = Counter(result(module) for module in modules)
    summary = ', '.join(f'{counts[name]} {name.lower()}' for name in [*RESULTS, *sorted(counts.keys() - RESULTS)])
    driven = any(module['testId'] in outcomes for module in modules)
    print(f"\n{modules[0]['description']} (plan {modules[0]['planId']}): {len(modules)} modules, {summary}\n")
    print_row(['Module', 'Result', *(['The app'] if driven else [])])
    print_row(['---', '---', *(['---'] if driven else [])])
    for module in modules:
        print_row([f"`{module['testName']}`", result(module), *([outcomes.get(module['testId'], 'not driven')] if driven else [])])


def print_row(cells):
    print(f"| {' | '.join(cells)} |")


def lists(entry, module):
    return fnmatch.fnmatch(module['testName'], entry['test-name']) and all(
        module['variant'].get(name) == value for name, value in entry['variant'].items()
    )


def main(reviews_file, export_dir):
    plans = exported_plans(export_dir)
    outcomes = app_outcomes(export_dir)
    for modules in plans:
        print_plan(modules, outcomes)

    reviews = json.loads(Path(reviews_file).read_text())
    in_review = [module for modules in plans for module in modules if result(module) == 'REVIEW']
    unlisted = [module for module in in_review if not any(lists(entry, module) for entry in reviews)]
    unused = [entry for entry in reviews if not any(lists(entry, module) for module in in_review)]

    for module in unlisted:
        print(f"Ended in REVIEW without an entry in {reviews_file}: {module['testName']} {json.dumps(module['variant'])}")
    for entry in unused:
        print(f"Listed in {reviews_file} but didn't end in REVIEW: {entry['test-name']} {json.dumps(entry['variant'])}")

    return 1 if unlisted or unused else 0


if __name__ == '__main__':
    sys.exit(main(*sys.argv[1:]))
