#!/usr/bin/env python3
"""Frozen real MediaWiki/SMW native render contract; no Lua or oracle dependency."""
from copy import deepcopy
from html import escape
import hashlib
import json
from pathlib import Path
from urllib.parse import parse_qsl, urlencode, urlsplit, urlunsplit
import sys

from html_contract import html_key

ROOT = Path(__file__).resolve().parents[1]
BASELINE = '2593e16944ef5b0c0c52f00dcbe748de2d71fd4f'
SNAPSHOT = ROOT / 'fixtures' / 'fullstack-contract.json'
RETIREMENT = SNAPSHOT.with_name('map-retirement-contract.json')
FORM_NAMES = {'New argument title', "Nouveau titre d'argument"}
NUMBER_NAMES = {
	'Argument_page_name': 'Argument_number',
	"Nom_de_page_d'argument": "Numéro_d'argument",
	'Debate_name': 'Debate_number',
	'Nom_de_débat': 'Numéro_de_débat',
}
NUMBER_PROPERTIES = set(NUMBER_NAMES.values())
SIDE_AUTHOR_PROPERTIES = {'Auteur_pour', 'Auteur_contre', 'Pro_author', 'Con_author'}
SECTION_PROPERTIES = {'Rubrique', 'Section'}
SECTION_REFERENCE = json.loads(SNAPSHOT.with_name('section-retirement-contract.json').read_text(encoding='utf-8'))
assert SECTION_REFERENCE['reference_commit'] == 'e6afc1a8827cd5dd0fc2e91e5aa4f0689ac9ce42'
assert SECTION_REFERENCE['reference_run'] == 47716881682
SECTION_FIXTURES = SECTION_REFERENCE['cases']
assert len(SECTION_FIXTURES) == 51
TOPIC_PROPERTIES = {'Sujet_de_débat', 'Debate_topic'}
TOPIC_REFERENCE = json.loads(SNAPSHOT.with_name('topic-retirement-contract.json').read_text(encoding='utf-8'))
assert TOPIC_REFERENCE['reference_commit'] == '3b4095750c60e1da95f553fb0b8a937c02f572b1'
assert TOPIC_REFERENCE['reference_run'] == 47722955212
TOPIC_FIXTURES = TOPIC_REFERENCE['cases']
assert len(TOPIC_FIXTURES) == 25
TOPIC_ERROR_FIXTURES = TOPIC_REFERENCE['error_subobjects']
assert set(TOPIC_ERROR_FIXTURES) == {'WD FS escaping and parameter boundaries'}


TITLE_REFERENCE = json.loads(SNAPSHOT.with_name('title-retirement-contract.json').read_text(encoding='utf-8'))
assert TITLE_REFERENCE['reference_commit'] == 'f58635226389198447db9c8900335987f6209021'
assert TITLE_REFERENCE['reference_run'] == 47809559237
TITLE_PROPERTIES = set(NUMBER_NAMES)
assert set(TITLE_REFERENCE['groups']) == TITLE_PROPERTIES
TITLE_CASES = {name: key for key, names in TITLE_REFERENCE['groups'].items() for name in names}
assert len(TITLE_CASES) == sum(map(len, TITLE_REFERENCE['groups'].values())) == 144
TITLE_PERSISTED = set(TITLE_REFERENCE['persisted'])
assert len(TITLE_PERSISTED) == 14 and TITLE_PERSISTED <= TITLE_CASES.keys()
TITLE_EXCEPTIONS = TITLE_REFERENCE['normalized_title_exceptions']
assert TITLE_EXCEPTIONS.keys() <= TITLE_CASES.keys()


METADATA_PROPERTIES = {
	'Mot-clé', 'Keyword', 'Auteur', 'Author', "Nom_d'ouvrage", 'Work_name',
	"Nom_d'article", 'Article_name', "Maison_d'édition", 'Publishing_house',
	"Lieu_d'édition", 'Place_of_publication', 'Nom_de_site_Internet', 'Website_name',
}
METADATA_REFERENCE = json.loads(SNAPSHOT.with_name('metadata-retirement-contract.json').read_text(encoding='utf-8'))
assert METADATA_REFERENCE['format'] == 1
assert METADATA_REFERENCE['reference_commit'] == '3ee51ad136f2ce67bcc894e28c8f67e99a5a4c12'
assert METADATA_REFERENCE['reference_run'] == 47844981817
assert METADATA_REFERENCE['reference_artifact'] == 16071631734
assert METADATA_REFERENCE['reference_sha256'] == 'db760e58e2b706befc4ec0504f057504ac19247efe0617a4dce367078912bc1b'
METADATA_CASES = {
	'semantic_snapshot': set(METADATA_REFERENCE['parser_cases']),
	'stored_semantics': set(METADATA_REFERENCE['stored_cases']),
}
assert len(METADATA_CASES['semantic_snapshot']) == 81 and len(METADATA_CASES['stored_semantics']) == 8
assert METADATA_CASES['stored_semantics'] <= METADATA_CASES['semantic_snapshot']


def former_properties(row):
	name = row['name']
	sections = SECTION_FIXTURES.get(name, {})
	topics = TOPIC_FIXTURES.get(name, {})
	result = {field: {**sections.get(field, {}), **topics.get(field, {})}
		for field in sections.keys() | topics.keys()}
	# The independently retained reference contains exactly one title
	# property per case, including all 14 stored snapshots. Its value
	# equals the fixture title's DB key except for two recorded cases.
	value = TITLE_EXCEPTIONS.get(name, row['title'].replace(' ', '_') + '#0##')
	fields = ['semantic_snapshot'] + (['stored_semantics'] if name in TITLE_PERSISTED else [])
	for field in fields:
		result.setdefault(field, {})[TITLE_CASES[name]] = [[9, value]]
	return result


# Exact former Page values from the immutable reference fixtures (the full-stack
# lab content language is English; only explicit lang=fr calls use FR names).
# These are comparison-only: actual parser and SQL snapshots must omit them.
SIDE_AUTHOR_FIXTURES = {
	'Dieu existe-t-il ?': {'Pro_author': ['Yann_Schmitt']},
	"Faut-il accepter l'immigration ?": {
		'Pro_author': ['Positivr_Studio', 'Simon_Verdiere'], 'Con_author': ['Collectif_Némésis']},
	'Un revenu de base doit-il être instauré ?': {'Pro_author': ['Contributeurs_de_Wikibéral', 'François_Jortay']},
	'Sitographie auteurs côtés': {'Pro_author': ['A', 'B'], 'Con_author': ['A', 'C']},
	'rich native debate en': {'Pro_author': ['Author'], 'Con_author': ['Author']},
	'rich native debate fr': {'Auteur_pour': ['Author'], 'Auteur_contre': ['Author']},
	'WD FS complete debate en': {'Con_author': ['Author']},
	'WD FS complete debate fr': {'Auteur_contre': ['Author']},
}


def own_form_id(url, page_id):
	if not isinstance(url, str):
		return url
	parts = urlsplit(url)
	if parts.path != '/w/index.php':
		return url
	pairs = parse_qsl(parts.query, keep_blank_values=True)
	# Intentional navigation migration, not a general URL normalization:
	# the frozen full-stack lab is English. Real FR/EN renderer tests assert
	# that the new direct destination, parent and role are actually emitted.
	direct = dict(pairs)
	if (len(pairs) == 3 and set(direct) == {'parent', 'relation', 'title'}
		and direct['title'] == 'Special:AddArgument'
		and direct['parent'] == str(page_id)
		and direct['relation'] in {'Pro argument', 'Con argument', 'Justification', 'Objection'}
		and not parts.fragment):
		legacy = [('New argument title[ID]', '@subject'),
			('New argument title[type]', direct['relation']),
			('_run', '1'), ('title', 'Special:RunQuery/New_argument_title')]
		return urlunsplit((parts.scheme, parts.netloc, parts.path, urlencode(legacy), parts.fragment))
	form_names = {name.replace(' ', '_') for name in FORM_NAMES}
	if not any(k == 'title' and any(v == 'Special:RunQuery/' + name for name in form_names) for k, v in pairs):
		return url
	# Only a verified reference to this fixture's own page ID is laboratory-specific.
	keys = {name + '[ID]' for name in FORM_NAMES}
	replaced = [(k, '@subject' if k in keys and v == str(page_id) else v) for k, v in pairs]
	return urlunsplit((parts.scheme, parts.netloc, parts.path, urlencode(replaced), parts.fragment))


def html_contract(html, page_id):
	events = []
	source = html_key(html)
	# MediaWiki generates the heading anchor and its TOC target from the
	# renamed text. Only these exact, related DOM events may be projected.
	has_assessment = any(e[0] == 'open' and e[1] == 'h2' and
		'wk-icon-selfeval' in (dict(e[2]).get('class') or '').split() for e in source)
	assessment_heading = False
	assessment_toc_link = False
	assessment_toc_text = False
	for event in source:
		if event[0] == 'open':
			tag, attrs = event[1:]
			classes = (dict(attrs).get('class') or '').split()
			if tag == 'h2':
				assessment_heading = 'wk-icon-selfeval' in classes
			if assessment_heading and tag == 'span' and 'mw-headline' in classes:
				attrs = [(k, 'Testez-vous' if k == 'id' and v == 'Situez-vous' else v) for k, v in attrs]
			if has_assessment and tag == 'a' and dict(attrs).get('href') == '#Situez-vous':
				assessment_toc_link = True
				attrs = [(k, '#Testez-vous' if k == 'href' else v) for k, v in attrs]
			if assessment_toc_link and tag == 'span' and 'toctext' in classes:
				assessment_toc_text = True
			attrs = [(k, own_form_id(v, page_id) if k in ('href', 'data-href') else v) for k, v in attrs]
			event = ('open', tag, attrs)
		elif event == ('close', 'h2'):
			assessment_heading = False
		elif event == ('close', 'a'):
			assessment_toc_link = assessment_toc_text = False
		elif (assessment_heading or assessment_toc_text) and event[0] == 'text':
			label = event[1].strip()
			if label == 'Testez-vous':
				raise ValueError('Obsolete French assessment heading')
			if label == 'Situez-vous':
				event = ('text', event[1].replace('Situez-vous', 'Testez-vous', 1))
		events.append(event)
	return events


def reject_retired_titles(snapshot):
	if TITLE_PROPERTIES.intersection(snapshot.get('properties', {})):
		raise ValueError('Retired semantic page title present in full-stack snapshot')
	for child in (snapshot.get('subobjects') or {}).values():
		reject_retired_titles(child)


def semantic_contract(snapshot, page_id, former_properties=None):
	reject_retired_titles(snapshot)
	result = deepcopy(snapshot)
	# Assert absence in the actual snapshot, including persisted SMW data.
	# Restore only the known historic fixture value in the comparison copy.
	properties = result.get('properties', {})
	if SIDE_AUTHOR_PROPERTIES.intersection(properties):
		raise ValueError('Retired side author property present in full-stack snapshot')
	if NUMBER_PROPERTIES.intersection(properties):
		raise ValueError('Retired semantic page number present in full-stack snapshot')
	if SECTION_PROPERTIES.intersection(properties):
		raise ValueError('Retired semantic section present in full-stack snapshot')
	if TOPIC_PROPERTIES.intersection(properties):
		raise ValueError('Retired semantic topic present in full-stack snapshot')
	if former_properties:
		assert former_properties.keys() <= SECTION_PROPERTIES | TOPIC_PROPERTIES | TITLE_PROPERTIES
		if properties == []:
			properties = result['properties'] = {}
		properties.update(former_properties)
	for name, number in NUMBER_NAMES.items():
		if name in properties:
			properties[number] = [[9, '@subject#0##']]
	return result



def digest(value):
	return hashlib.sha256(json.dumps(value, ensure_ascii=False, sort_keys=True,
		separators=(',', ':'), allow_nan=False).encode('utf-8')).hexdigest()


def verify_metadata_retirement(rows):
	# A second, exact oracle: raw parser/store property maps from the last
	# successful full-stack artifact, minus only the fourteen bilingual
	# names. No projection or filtering is performed on the candidate maps.
	observed = []
	removed_errors = {}
	for row in rows:
		name = row['name']
		variant = row['variants']['optimized']
		for field in ('semantic_snapshot', 'stored_semantics'):
			if field not in variant:
				continue
			snapshot = variant[field]
			assert set(snapshot) == {'properties', 'subobjects'}
			properties = snapshot['properties']
			if METADATA_PROPERTIES.intersection(properties):
				raise ValueError(f'{name}/{field}: retired metadata is still present')
			observed.append([name, field, properties])
			indices = METADATA_REFERENCE['parser_errors'].get(name, []) if field == 'semantic_snapshot' else []
			former = {METADATA_REFERENCE['error_ids'][i] for i in indices}
			children = snapshot['subobjects'] or {}
			if children:
				raise ValueError(f'{name}/{field}: unexpected remaining semantic subobject')
			for child in children.values():
				if child != {'properties': [], 'subobjects': []}:
					raise ValueError(f'{name}/{field}: changed semantic subobject')
			if former - set(children):
				removed_errors[name + '/' + field] = sorted(former - set(children))
	assert len(observed) == 158
	if digest(observed) != METADATA_REFERENCE['remaining_property_digest']:
		raise ValueError('Nonmetadata parser or persisted properties changed')
	# Report each disappearance of a known empty historical SMW error.
	# Review these identities before merging this candidate. No new or
	# nonempty error subobject is accepted.
	assert len(removed_errors) == 34 and sum(map(len, removed_errors.values())) == 67
	print('METADATA_RETIRED_ERRORS ' + json.dumps(removed_errors, sort_keys=True))
	print('PASS: all 158 exact remaining parser and persisted property maps')


def projected_fields(variant, page_id, former_properties=None):
	result = {}
	for key, value in variant.items():
		if key == 'milliseconds':
			continue
		if key == 'html':
			value = html_contract(value, page_id)
		elif key in ('semantic_snapshot', 'stored_semantics'):
			value = semantic_contract(value, page_id, (former_properties or {}).get(key))
		elif key == 'properties' and isinstance(value, dict) and 'wikidebates-debate-topic' in value:
			# The new property has separate value/persistence tests and its
			# presence is checked against the real native renderer in PHP.
			# Compare every historical page property unchanged.
			value = dict(value)
			topic = json.loads(value.pop('wikidebates-debate-topic'))
			if not (topic in ({'ambiguous': True}, {'unsupported': True}) or
				(isinstance(topic, dict) and set(topic) == {'topic'} and isinstance(topic['topic'], str))):
				raise ValueError('Malformed native debate topic projection')
			if not value:
				value = []
		elif key == 'templates':
			value = {ns: sorted(pages) for ns, pages in (value or {}).items()}
		elif key == 'links':
			value = sorted((link[0], link[1]) for link in value)
		result[key] = value
	return result


def restore_former_topic_errors(variant, name):
	# The immutable pre-retirement artifact contains one error subobject
	# produced by the invalid topic value A=B | C & "D". Only that exact
	# subobject disappeared; the unrelated invalid keyword error remains.
	former = TOPIC_ERROR_FIXTURES.get(name, {})
	if not former:
		return variant
	result = dict(variant)
	for field, errors in former.items():
		assert field == 'semantic_snapshot'
		snapshot = deepcopy(result[field])
		assert all(value == {'properties': [], 'subobjects': []} for value in errors.values())
		if snapshot['subobjects'] == []:
			snapshot['subobjects'] = {}
		if errors.keys() & snapshot['subobjects'].keys():
			raise ValueError('Retired topic error remains in full-stack snapshot')
		snapshot['subobjects'].update(errors)
		result[field] = snapshot
	return result


def entry(row):
	page_id = row['subject_id']
	if type(page_id) is not int or page_id <= 0 or not row['full_stack']:
		raise ValueError('Invalid fixture identity')
	source = row['source_sha256']
	if len(source) != 64 or any(c not in '0123456789abcdef' for c in source):
		raise ValueError('Invalid fixture source digest')
	return {'name': row['name'], 'title': row['title'], 'source_sha256': source,
		'seo_fixture': row['seo_fixture'],
		'fields': {k: digest(v) for k, v in projected_fields(
			restore_former_topic_errors(row['variants']['optimized'], row['name']), page_id,
			former_properties(row)).items()}}


def validate_rows(rows):
	if len(rows) != 144:
		raise ValueError('Expected 144 real render fixtures')
	entries = [entry(row) for row in rows]
	if len({row['name'] for row in entries}) != len(entries):
		raise ValueError('Repeated fixture name')
	if sum('stored_semantics' in row['fields'] for row in entries) != 14:
		raise ValueError('Missing persisted semantic snapshots')
	return entries


# Exact fixture-local inverse of the one removed Page Forms hidden input.
# This is not a general HTML normalization. All historical hashes remain
# unchanged, and the actual rendered HTML must contain only the target.
INITIALIZATION_INPUTS = {
	'argument init-fr': ('Argument_pour', 'titre-affiché'),
	'argument init-en': ('Pro_argument', 'displayed-title'),
	'argument initialization-fr-pro': ('Argument_pour', 'titre-affiché'),
	'argument initialization-fr-con': ('Argument_contre', 'titre-affiché'),
	'argument initialization-fr-justification': ('Justification', 'titre-affiché'),
	'argument initialization-fr-objection': ('Objection', 'titre-affiché'),
	'argument initialization-en-pro': ('Pro_argument', 'displayed-title'),
	'argument initialization-en-con': ('Con_argument', 'displayed-title'),
	'argument initialization-en-justification': ('Justification', 'displayed-title'),
	'argument initialization-en-objection': ('Objection', 'displayed-title'),
}


def historical_initialization_html(name, html, title):
	role, label = INITIALIZATION_INPUTS[name]
	prefix = role + '[99]'
	page = f'<input type="hidden" value="{escape(title, quote=True)}" name="{prefix}[page]" />'
	former = page.replace('[page]"', f'[{label}]"')
	if html.count(page) != 1 or any(f'name="{prefix}[{key}]"' in html for key in ('titre-affiché', 'displayed-title')):
		raise ValueError('Missing page-only initialization field: ' + name)
	pos = html.index(page)
	form = html.rfind('<form class="autoedit-data">', 0, pos)
	if form < 0 or '</form>' in html[form:pos] or '</form>' not in html[pos:]:
		raise ValueError('Initialization input not in autoedit form: ' + name)
	return html.replace(page, page + former, 1)


def verify(renders_path, snapshot_path=SNAPSHOT):
	contract = json.loads(snapshot_path.read_text(encoding='utf-8'))
	if contract['format'] != 1 or contract['baseline'] != BASELINE:
		raise ValueError('Invalid baseline provenance')
	rows = json.loads(renders_path.read_text(encoding='utf-8'))
	if any(set(row['variants']) not in ({'optimized'}, {'optimized', 'before-optimized'}) for row in rows):
		raise ValueError('Unexpected native-only variant')
	actual = validate_rows(rows)
	verify_metadata_retirement(rows)
	# Keep the existing map-retirement hashes. The number comparison above
	# validates absence first, then reconstructs only the historical ID value.
	expected = deepcopy(contract['cases'])
	retirement = json.loads(RETIREMENT.read_text(encoding='utf-8'))
	assert retirement['format'] == 1 and retirement['reference_commit'] == 'a7f95875df031adde80568402855a58bd3271800'
	changes = retirement['fullstack_fields']
	assert set(changes) == {row['name'] for row in expected}
	# Derive exact replacement source hashes from the unchanged standalone fixtures.
	init_cases = json.loads((ROOT / 'fixtures' / 'argument-cases.json').read_text(encoding='utf-8'))
	init_hashes = {}
	for case in init_cases:
		if 'init_rows' not in case:
			continue
		args = case['args']
		old_source = '{{#argument:render' + ''.join('|' + k + '=' + v.replace('|', '{{!}}') for k, v in args.items()) + '}}<references/>'
		new_source = old_source.replace(args['initialization'], args['initialization'][:-3] + '2147483647', 1)
		init_hashes['argument ' + case['name']] = (hashlib.sha256(old_source.encode()).hexdigest(), hashlib.sha256(new_source.encode()).hexdigest())
	for row in expected:
		if row['name'] in init_hashes:
			old_hash, new_hash = init_hashes[row['name']]
			assert row['source_sha256'] == old_hash
			row['source_sha256'] = new_hash
		fields = changes[row['name']]
		assert fields.keys() <= {'semantic_snapshot', 'stored_semantics'}
		assert fields.keys() <= row['fields'].keys()
		row['fields'].update(fields)
		# Creation may be rendered before the parent relation is indexed. Only
		# this exact same-day fixture intentionally becomes uncacheable; retain
		# every other original field hash and require the actual expiry to be 0.
		if row['name'] == 'argument init-today':
			assert row['source_sha256'] == 'd862360fcd92708b0a9965eaf070393e2a333e2def38c1350dd61fdd84e07702'
			row['fields']['expiry'] = digest(0)
	quotation = json.loads(SNAPSHOT.with_name('quotation-typography-contract.json').read_text(encoding='utf-8'))
	assert quotation['format'] == 1
	quote_fields = quotation['fullstack_html']
	assert set(quote_fields) <= {row['name'] for row in expected}
	for row in expected:
		if row['name'] in quote_fields:
			old, new = quote_fields[row['name']]
			assert row['fields']['html'] == old
			row['fields']['html'] = new
	# Expected-only change from the successful, independent #354 artifact:
	# remove the exact obsolete section and its TOC item, renumber later entries.
	# Every non-HTML field and all unaffected HTML fingerprints stay frozen.
	assessment = json.loads(SNAPSHOT.with_name('assessment-retirement-contract.json').read_text(encoding='utf-8'))
	assert assessment['format'] == 1
	assert assessment['reference_commit'] == 'f4cd2017c24de61662bc15a53f41b65264803175'
	assert assessment['reference_run'] == 48063369666
	assert len(assessment['html']) == 42
	assert set(assessment['html']) <= {row['name'] for row in expected}
	for row in expected:
		if row['name'] in assessment['html']:
			old, new = assessment['html'][row['name']]
			assert row['fields']['html'] == old
			row['fields']['html'] = new
	for row in rows:
		assert 'wk-auto-id' not in row['variants']['optimized']['html']
	assert TITLE_CASES.keys() == {row['name'] for row in expected}
	assert (SECTION_FIXTURES.keys() | TOPIC_FIXTURES.keys() | TOPIC_ERROR_FIXTURES.keys()) <= {row['name'] for row in expected}
	assert not TOPIC_ERROR_FIXTURES.keys() & SIDE_AUTHOR_FIXTURES.keys()
	for row in actual:
		assert former_properties(row).keys() <= row['fields'].keys()
	if len(expected) != len(actual):
		raise ValueError('Unexpected contract size')
	for want, got, row in zip(expected, actual, rows, strict=True):
		# Keep every independent historical field digest. If an old fixture had
		# side author annotations, reconstruct only those exact known values in
		# a comparison copy; the actual semantic data has already been checked
		# for absence. A missing template expansion in the English lab may
		# mean an old fixture never had those annotations, in which case its
		# unchanged digest already matches and no reconstruction is needed.
		former = SIDE_AUTHOR_FIXTURES.get(want['name'], {})
		for field in ('semantic_snapshot', 'stored_semantics'):
			if want['name'] in METADATA_CASES[field]:
				# This affected snapshot was already compared to its independent
				# pre-retirement oracle by verify_metadata_retirement. Keep all
				# unaffected historical semantic and nonsemantic digests.
				assert field in want['fields'] and field in got['fields']
				del want['fields'][field]
				del got['fields'][field]
				continue
			if former and field in got['fields'] and got['fields'][field] != want['fields'][field]:
				comparison = semantic_contract(row['variants']['optimized'][field], row['subject_id'],
					former_properties(row).get(field))
				comparison['properties'].update({
					key: [[9, title + '#0##'] for title in sorted(titles)]
					for key, titles in former.items()
				})
				got['fields'][field] = digest(comparison)
		if want['name'] in METADATA_REFERENCE['parser_errors']:
			# The two complete artifacts show exactly these 34 cases lose
			# only the final tooltip module with their 67 empty SMW error
			# subobjects. Preserve the historical digest and require the
			# actual candidate not to load the redundant module.
			modules = row['variants']['optimized']['modules']
			assert isinstance(modules, list) and 'ext.smw.tooltip' not in modules
			got['fields']['modules'] = digest([*modules, 'ext.smw.tooltip'])
		if want['name'] in INITIALIZATION_INPUTS:
			restored = historical_initialization_html(want['name'], row['variants']['optimized']['html'], row['title'])
			got['fields']['html'] = digest(html_contract(restored, row['subject_id']))
		if want != got:
			keys = sorted(k for k in want['fields'].keys() | got['fields'].keys()
				if want['fields'].get(k) != got['fields'].get(k))
			raise ValueError(f"{want['name']}: fixture identity or fields changed: {keys}")
	print('PASS: 144 frozen full-stack render cases, including 14 persisted semantic snapshots')


def self_test():
	url = '/w/index.php?New+argument+title%5BID%5D=31&title=Special%3ARunQuery%2FNew_argument_title'
	assert '%40subject' not in own_form_id(url, 32)
	assert '%40subject' in own_form_id(url, 31)
	assert own_form_id('/wiki/Test?New+argument+title%5BID%5D=31', 31).endswith('=31')
	direct = '/w/index.php?parent=31&relation=Pro+argument&title=Special%3AAddArgument'
	legacy = '/w/index.php?New+argument+title%5BID%5D=31&New+argument+title%5Btype%5D=Pro+argument&_run=1&title=Special%3ARunQuery%2FNew_argument_title'
	assert own_form_id(direct, 31) == own_form_id(legacy, 31)
	assert own_form_id(direct, 32) == direct
	for changed in (direct + '&extra=1', direct + '#fragment', direct.replace('Pro+argument', 'Unknown')):
		assert own_form_id(changed, 31) == changed
	data = {'properties': {'Other': [[9, '31#0##']]}, 'subobjects': {}}
	former_title = {'Argument_page_name': [[9, 'Child#0##']]}
	assert semantic_contract(data, 31, former_title)['properties'] == {
		**data['properties'], **former_title, 'Argument_number': [[9, '@subject#0##']]}
	assert data['properties'] == {'Other': [[9, '31#0##']]}
	assert semantic_contract({'properties': [], 'subobjects': []}, 31, former_title)['properties'] == {
		**former_title, 'Argument_number': [[9, '@subject#0##']]}
	for property_name in TITLE_PROPERTIES:
		invalid = {'properties': {property_name: [[9, 'Child#0##']]}}
		for snapshot in (invalid, {'properties': {}, 'subobjects': {'child': invalid}}):
			try:
				semantic_contract(snapshot, 31)
			except ValueError:
				pass
			else:
				raise AssertionError('Retired title property not rejected')
	try:
		semantic_contract({'properties': {'Argument_number': [[9, '31#0##']]}}, 31)
	except ValueError:
		pass
	else:
		raise AssertionError('Retired property not rejected')
	assert semantic_contract({'properties': {'Author': [[9, 'Author#0##']]}}, 31,
		{'Section': [[9, 'Science#0##']]})['properties'] == {
		'Author': [[9, 'Author#0##']], 'Section': [[9, 'Science#0##']]}
	# Only the one known topic error is restored in a comparison copy.
	error_name = 'WD FS escaping and parameter boundaries'
	error = TOPIC_ERROR_FIXTURES[error_name]['semantic_snapshot']
	raw = {'semantic_snapshot': {'properties': {}, 'subobjects': {
		'other-error': {'properties': [], 'subobjects': []}}}}
	restored = restore_former_topic_errors(raw, error_name)
	assert restored['semantic_snapshot']['subobjects'] == {**raw['semantic_snapshot']['subobjects'], **error}
	assert restore_former_topic_errors(raw, 'unrelated case') is raw
	try:
		restore_former_topic_errors(restored, error_name)
	except ValueError:
		pass
	else:
		raise AssertionError('Retired topic error not rejected')
	for name in SECTION_PROPERTIES | SIDE_AUTHOR_PROPERTIES | TOPIC_PROPERTIES:
		try:
			semantic_contract({'properties': {name: [[9, 'Author#0##']]}}, 31)
		except ValueError:
			pass
		else:
			raise AssertionError('Retired side author property not rejected')
	assert projected_fields({'properties': {'displaytitle': 'A',
		'wikidebates-debate-topic': '{"topic":"0"}'}}, 31) == {'properties': {'displaytitle': 'A'}}
	assert projected_fields({'properties': {'wikidebates-debate-topic': '{"topic":""}'}}, 31) == {'properties': []}
	assert projected_fields({'properties': {'other-new-property': 'A'}}, 31) == {'properties': {'other-new-property': 'A'}}
	try:
		projected_fields({'properties': {'wikidebates-debate-topic': '{"topic":1}'}}, 31)
	except ValueError:
		pass
	else:
		raise AssertionError('Malformed native topic accepted')
	assert digest(html_contract('<p>Changed</p>', 31)) != digest(html_contract('<p>Original</p>', 31))
	assert html_contract('<h2 class="wk-icon-selfeval"><span>Situez-vous</span></h2>',31) == html_key('<h2 class="wk-icon-selfeval"><span>Testez-vous</span></h2>')
	assert html_contract('<h2>Situez-vous</h2><p>Situez-vous</p>',31) == html_key('<h2>Situez-vous</h2><p>Situez-vous</p>')
	section = '<a href="#Situez-vous"><span class="toctext">Situez-vous</span></a><h2 class="wk-icon-selfeval"><span class="mw-headline" id="Situez-vous">Situez-vous</span></h2>'
	assert html_contract(section,31) == html_key(section.replace('Situez-vous','Testez-vous'))
	link = '<a href="#Situez-vous">Situez-vous</a>'
	assert html_contract(link,31) == html_key(link)
	try:
		html_contract('<h2 class="wk-icon-selfeval">Testez-vous</h2>',31)
	except ValueError:
		pass
	else:
		raise AssertionError('Obsolete assessment heading accepted')


if __name__ == '__main__':
	self_test()
	if len(sys.argv) == 2:
		verify(Path(sys.argv[1]))
	else:
		raise SystemExit('Usage: fullstack_contract.py renders.json')
