import runpy
import unittest
from pathlib import Path
from unittest.mock import patch

check = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'tools/status.py'))['check']


class Pipeline(unittest.TestCase):
    def test_status(self):
        with patch.dict(check.__globals__) as env:
            from unittest.mock import Mock
            conn = env['HTTPSConnection'] = Mock()
            response = conn.return_value.getresponse.return_value
            response.status = 200
            body = b'{"version":"6.0.0","environment":"staging","attention":false,"reserved":false,"pending":false,"rollback":true}'
            args = ('https://site.example.org/wp', 'a'*64, 'staging')
            response.read.return_value = body
            self.assertTrue(check(*args))
            self.assertFalse(check(*args[:2], 'production'))
            for field in [b'attention', b'reserved', b'pending']:
                response.read.return_value = body.replace(field+b'":false', field+b'":true')
                self.assertFalse(check(*args))
            response.status = 302
            self.assertFalse(check(*args))
            self.assertEqual(conn.call_count, 6)
            with self.assertRaises(ValueError):
                check('http://site.example.org', *args[1:])


if __name__ == '__main__':
    unittest.main()
