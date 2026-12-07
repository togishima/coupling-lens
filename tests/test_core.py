import json
import unittest
from pathlib import Path
from coupling_lens import analyze, lcs


def unit(name, operations=None, resources=None, kind='static-lexical'):
    u={'id':name,'file':name+'.ts','line':1}
    if operations is not None: u.update(operations=operations, sequence_kind=kind)
    if resources is not None: u['resources']=resources
    return u


def run(*units, cochanges=None):
    return analyze({'schema_version':1,'snapshot':'test','units':list(units),'cochanges':cochanges or []})


class CoreTest(unittest.TestCase):
    def test_example_replay(self):
        data=json.loads((Path(__file__).resolve().parents[1]/'fixtures/example-replay.json').read_text())
        result=analyze(data)
        top=result['candidates'][0]
        self.assertEqual({top['a']['id'],top['b']['id']},{'REST endpoint','MCP endpoint'})
        self.assertEqual(top['signals']['behavior'],1.0)
        self.assertEqual(len(top['common_operations']),10)
        a,b=data['units'][0]['operations'],data['units'][2]['operations']
        self.assertEqual(2*len(lcs(a,b))/(len(a)+len(b)),.48)
        self.assertEqual(top['pattern'],'extract-use-case-candidate')
        self.assertIsNone(top['signals']['cochange_file_level'])
    def test_reverse_order_is_not_use_case(self):
        r=run(unit('a',['a','b','c','d'],['r','s']),unit('b',['d','c','b','a'],['r','s']))
        self.assertEqual(r['candidates'][0]['pattern'],'shared-resource-review')
        self.assertEqual(r['candidates'][0]['signals']['behavior'],.25)
    def test_short_sequence_not_enough(self):
        self.assertEqual(run(unit('a',['log'],['r']),unit('b',['log'],['r']))['candidates'],[])
    def test_missing_resources_unknown(self):
        c=run(unit('a',['a','b','c']),unit('b',['a','b','c'],['r']))['candidates'][0]
        self.assertIsNone(c['signals']['resource'])
        self.assertEqual(c['pattern'],'similar-operation-sequence')
    def test_empty_resources_distinct_from_missing(self):
        c=run(unit('a',['a','b','c'],[]),unit('b',['a','b','c'],['r']))['candidates'][0]
        self.assertEqual(c['signals']['resource'],0)
    def test_different_sequence_kind(self):
        c=run(unit('a',['a','b','c'],['r','s']),unit('b',['a','b','c'],['r','s'],'runtime'))['candidates'][0]
        self.assertIsNone(c['signals']['behavior'])
    def test_cochange(self):
        c=run(unit('a',['a','b','c']),unit('b',['a','b','c']),cochanges=[dict(a='a.ts',b='b.ts',both=6,count_a=10,count_b=12)])['candidates'][0]
        self.assertEqual(c['signals']['cochange_file_level'],.375)
    def test_input_order_stability(self):
        a,b=unit('a',['a','b','c'],['r','s']),unit('b',['a','b','c'],['s','r'])
        self.assertEqual(run(a,b),run(b,a))
    def test_duplicate_id(self):
        with self.assertRaises(ValueError): run(unit('a'),unit('a'))
    def test_long_sequence_skipped(self):
        self.assertIsNone(lcs(['a']*501,['a']))
    def test_disjoint_units(self):
        self.assertEqual(run(unit('a',['a']),unit('b',['b']))['candidate_pairs_considered'],0)
