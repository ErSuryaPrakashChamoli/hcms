"""Writes tests/Fixtures/column-limits.json: the length and range limits production's database enforces, per column.

SQLite, which the feature tests run on, keeps no column lengths and no numeric ranges, so a value too long or too
large for its column passes every test and fails only on MariaDB ("Data too long", "Out of range value"). The tests
check every insert and update against this file (tests/Support/ColumnLimits.php).

Regenerate after a migration changes a column, from a MariaDB or MySQL database migrated from scratch:
    php artisan migrate:fresh --database=<a disposable connection>      # or use an existing fresh-install copy
    mariadb -h <host> -P <port> -u <user> -p -N -B -e "<the query printed by: python3 -I tools/column-limits/export.py --query <database>>" \
      | python3 -I tools/column-limits/export.py --write tests/Fixtures/column-limits.json
"""
import json, sys

QUERY = ("SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, IFNULL(CHARACTER_MAXIMUM_LENGTH, ''), IFNULL(NUMERIC_PRECISION, ''), "
         "IFNULL(NUMERIC_SCALE, ''), IF(COLUMN_TYPE LIKE '%unsigned%', 1, 0) FROM information_schema.COLUMNS "
         "WHERE TABLE_SCHEMA = '{db}' AND DATA_TYPE IN ('varchar','char','tinytext','text','mediumtext','decimal','tinyint',"
         "'smallint','mediumint','int','timestamp') ORDER BY TABLE_NAME, ORDINAL_POSITION")

if sys.argv[1] == '--query':
    print(QUERY.format(db=sys.argv[2]))
    sys.exit(0)

limits = {}
for line in sys.stdin.read().splitlines():
    table, column, kind, chars, precision, scale, unsigned = line.split('\t')
    if kind in ('varchar', 'char'):
        entry = {'type': 'string', 'max': int(chars)}
    elif kind in ('tinytext', 'text', 'mediumtext'):
        entry = {'type': 'text', 'bytes': {'tinytext': 255, 'text': 65535, 'mediumtext': 16777215}[kind]}
    elif kind == 'decimal':
        entry = {'type': 'decimal', 'precision': int(precision), 'scale': int(scale)}
    elif kind == 'timestamp':
        entry = {'type': 'timestamp'}
    else:
        entry = {'type': 'integer', 'size': kind, 'unsigned': unsigned == '1'}
    limits.setdefault(table, {})[column] = entry
with open(sys.argv[2], 'w') as out:
    json.dump(limits, out, indent=1, sort_keys=True)
    out.write('\n')
print(f'{sum(len(c) for c in limits.values())} columns in {len(limits)} tables')
