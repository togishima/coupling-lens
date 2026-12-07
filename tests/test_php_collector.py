import json
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

from coupling_lens import analyze

ADAPTER = Path(__file__).resolve().parents[1] / 'adapters/php'
COLLECTOR = ADAPTER / 'collect_resources.php'
READY = shutil.which('php') is not None and (ADAPTER / 'vendor/autoload.php').exists()


@unittest.skipUnless(READY, 'needs php and `composer install` in adapters/php')
class PhpCollectorTest(unittest.TestCase):
    def collect(self, files, *extra_args):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp) / 'app'
            for rel, code in files.items():
                path = root / rel
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text('<?php\n' + code)
            out = Path(tmp) / 'evidence.json'
            subprocess.run(['php', str(COLLECTOR), str(root), '--snapshot', 'test', '--output', str(out), *extra_args],
                           check=True, capture_output=True)
            return json.loads(out.read_text())

    def test_two_closures_on_one_line_get_distinct_ids(self):
        evidence = self.collect({'src/Bins.php': (
            'namespace App;\n'
            'class Bins {\n'
            '    public function make() {\n'
            '        return [fn($a) => strlen($a), fn($b) => trim($b)];\n'
            '    }\n'
            '}\n'
        )})
        ids = [u['id'] for u in evidence['units']]
        self.assertEqual(len(ids), len(set(ids)))
        self.assertIn('php:src/Bins.php:App\\Bins::make::closure@5', ids)
        self.assertIn('php:src/Bins.php:App\\Bins::make::closure@5#2', ids)
        analyze(evidence)  # the core rejects duplicate unit IDs

    def test_exclude_skips_directories_by_name(self):
        files = {
            'src/Service.php': 'namespace App;\nclass Service { public function run() { return trim("a"); } }\n',
            'database/seeders/DemoSeeder.php': 'namespace Database\\Seeders;\nclass DemoSeeder { public function run() { return trim("a"); } }\n',
        }
        self.assertEqual(
            {u['file'] for u in self.collect(files)['units']},
            {'src/Service.php', 'database/seeders/DemoSeeder.php'})
        self.assertEqual(
            {u['file'] for u in self.collect(files, '--exclude', 'seeders')['units']},
            {'src/Service.php'})


if __name__ == '__main__':
    unittest.main()
