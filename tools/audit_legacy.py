"""Read-only static inventory. Writes metadata only beneath this checkout's docs/audit.

Usage: python tools/audit_legacy.py [--verify]
Never loads PHP, connects to a DB, or reads vendor, logs, dumps or runtime caches.
"""
import argparse
import collections
import csv
import hashlib
import io
import json
import re
from pathlib import Path

SOURCE = Path('C:/Сайты/intersity.site')
OUTPUT = Path(__file__).resolve().parents[1] / 'docs' / 'audit'
SKIP = {'vendor', '.git', '.idea', 'runtime', 'node_modules', 'cache'}
TEXT = {'.php', '.js', '.css', '.scss', '.json', '.yml', '.yaml', '.md', '.txt'}


def inventory():
    groups = collections.Counter()
    records, actions, tables, imports, links, web_php = [], [], [], [], [], []
    for path in sorted(SOURCE.rglob('*')):
        if not path.is_file():
            continue
        rel = path.relative_to(SOURCE)
        groups[rel.parts[0]] += 1
        published_assets = len(rel.parts) > 3 and rel.parts[1:3] == ('web', 'assets')
        if published_assets or set(rel.parts[:-1]) & SKIP or path.suffix.lower() in {'.sql', '.log', '.phar', '.zip', '.gz'}:
            continue
        raw = path.read_bytes()
        records.append({'path': rel.as_posix(), 'bytes': len(raw), 'sha256': hashlib.sha256(raw).hexdigest()})
        if path.suffix.lower() not in TEXT:
            continue
        content = raw.decode('utf-8-sig', errors='replace')
        if rel.parts[0] == 'frontend':
            for match in re.finditer(r'public\s+function\s+action([A-Z]\w*)\s*\(([^)]*)\)', content):
                slug = re.sub(r'(?<!^)([A-Z])', r'-\1', match[1]).lower()
                controller = path.stem.removesuffix('Controller').lower()
                actions.append({'path': rel.as_posix(), 'line': content.count('\n', 0, match.start()) + 1,
                                'route': f'/{controller}/{slug}', 'parameters': match[2]})
            for match in re.finditer(r'use\s+(backend\\[\w\\]+)', content):
                imports.append({'path': rel.as_posix(), 'import': match[1]})
            # Only relative URL literals, no query strings, tokens or external URLs.
            for match in re.finditer(r'''["'](/(?:guest|steps|transfer|user|api|auxx|site|auth)/[a-z][a-z-]*)''', content):
                links.append({'path': rel.as_posix(), 'route': match[1]})
            if rel.parts[1:2] == ('web',) and path.suffix == '.php':
                web_php.append(rel.as_posix())
        for match in re.finditer(r'''function\s+tableName\s*\([^)]*\)\s*(?::\s*\w+)?\s*\{\s*(?://[^\n]*\n\s*)*return\s+['"]([^'"]+)''', content):
            tables.append({'path': rel.as_posix(), 'table': match[1]})
    lock = json.loads((SOURCE / 'composer.lock').read_text(encoding='utf-8'))
    return {'source': str(SOURCE), 'counts_all_files_by_top_level': dict(sorted(groups.items())),
            'excluded_directory_names': sorted(SKIP), 'files': records,
            'frontend_declared_actions': actions, 'frontend_backend_imports': imports,
            'model_table_mapping': tables, 'frontend_route_literals': links,
            'php_under_public_web': web_php,
            'locked_packages': [{'name': p['name'], 'version': p['version']} for p in lock['packages']]}


def route_register(data):
    output = io.StringIO(newline='')
    writer = csv.writer(output, lineterminator='\n')
    writer.writerow(['source', 'line', 'declared_route', 'parameters', 'migration_decision'])
    for action in data['frontend_declared_actions']:
        route = action['route']
        decision = 'port_public_scenario_with_authorization'
        if '/web/' in action['path']:
            decision = 'exclude_php_from_public_assets'
        elif route in {
            '/guest/pay', '/guest/success', '/guest/fail',
            '/steps/pay', '/steps/success', '/steps/fail',
        }:
            decision = 'exclude_online_payment'
        elif route in {
            '/transfer/index', '/transfer/groupe', '/transfer/raspisanie',
            '/guest/findreis', '/steps/findreis', '/auxx/get-flight', '/api/setdate',
        }:
            decision = 'exclude_group_transfer'
        elif route.startswith(('/base/', '/tgram/', '/hook/', '/telega/')):
            decision = 'exclude_generic_crud_or_operational_integration_review_live_usage'
        elif route in {'/guest/null', '/steps/null', '/api/saldo', '/site/tag', '/api/get-user', '/api/getseo', '/api/send'}:
            decision = 'exclude_maintenance_or_unsafe_generic_endpoint'
        elif route in {'/user/orders', '/user/close', '/user/booking', '/user/payment'}:
            decision = 'port_own_account_read_only_group_history_without_actions'
        elif route.startswith(('/transfer/', '/guest/', '/steps/')):
            decision = 'port_individual_only_types_2_3_4_with_owner_check_no_payment'
        elif route.startswith('/api/'):
            decision = 'review_public_callers_and_schema_before_port'
        elif route.startswith('/auth/'):
            decision = 'compatibility_alias_after_usage_review'
        writer.writerow([action['path'], action['line'], route, action['parameters'], decision])
    return output.getvalue()


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--verify', action='store_true')
    args = parser.parse_args()
    data = inventory()
    target = OUTPUT / 'legacy-inventory.json'
    routes = OUTPUT / 'route-register.csv'
    if args.verify:
        previous = json.loads(target.read_text(encoding='utf-8'))
        if previous != data:
            raise SystemExit('Inventory changed; inspect source differences before updating baseline.')
        if routes.read_text(encoding='utf-8') != route_register(data):
            raise SystemExit('Route register differs from the inventory.')
        print('Read-only source inventory verified: no differences from audit baseline.')
    else:
        OUTPUT.mkdir(parents=True, exist_ok=True)
        target.write_text(json.dumps(data, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
        routes.write_text(route_register(data), encoding='utf-8', newline='')
        print(json.dumps({key: len(data[key]) for key in ['files', 'frontend_declared_actions', 'model_table_mapping', 'frontend_backend_imports', 'php_under_public_web']}, ensure_ascii=False))
