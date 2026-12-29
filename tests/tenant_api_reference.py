#!/usr/bin/env python3
"""The local reference is a deterministic, tenant-only view of the public contract."""
import importlib.util
import json
from pathlib import Path
from jsonschema import Draft202012Validator, FormatChecker

root=Path(__file__).resolve().parents[1]
module=importlib.util.spec_from_file_location('tenant_reference',root/'tests/export_tenant_openapi.py')
export=importlib.util.module_from_spec(module);module.loader.exec_module(export)
source=json.loads((root/'website/public/api-openapi-v2.json').read_text())
actual=json.loads((root/'app/pbx_api_docs/reference.json').read_text())
assert actual==export.reference(source)
checks=1
for path,operations in actual['paths'].items():
    assert not path.startswith(('/instance','/resellers','/me','/staff'))
    for method,operation in operations.items():
        assert operation==source['paths'][path][method]
        if path == '/version':
            assert method == 'get' and operation['security'] == []
        else:
            assert operation['x-required-scope'] in [*export.TENANT_SCOPES,'any']
        checks+=2
        for response in operation['responses'].values():
            for content in response.get('content',{}).values():
                if 'example' in content:
                    schema={**content['schema'],'components':actual['components']}
                    Draft202012Validator(schema,format_checker=FormatChecker()).validate(content['example'])
                    checks+=1
        for content in operation.get('requestBody',{}).get('content',{}).values():
            if 'example' in content:
                schema={**content['schema'],'components':actual['components']}
                assert not list(Draft202012Validator(schema,format_checker=FormatChecker()).iter_errors(content['example']))
                checks+=1
for required in ['/services','/templates','/pbx/{domain_uuid}/users','/pbx/{domain_uuid}/trunks','/pbx/{domain_uuid}/dids','/pbx/{domain_uuid}/actions/call-me-back','/keys','/tenants/{tenant_uuid}/backups']:
    assert required in actual['paths'];checks+=1
assert actual['servers'][0]['url']=='/api/v2'
assert actual['info']['version']==actual['x-changelog'][0]['version']
prefix='/pbx/{domain_uuid}/extension-'
minutes=actual['paths'][prefix+'minutes/{number}']
log=actual['paths'][prefix+'call-log/{number}']
assert set(log)=={'get'} and log['get']['x-required-scope']=='pbx:read'
assert minutes['get']['x-required-scope']=='pbx:read' and minutes['post']['x-required-scope']=='pbx:write'
checks+=4
for op in [log['get'],minutes['get'],minutes['post']]:
    assert 'example' in op['responses']['200']['content']['application/json']
    checks+=1
limits=minutes['post']['requestBody']['content']['application/json']['schema']
for field in ('national_minutes','international_minutes','combined_minutes'):
    assert limits['properties'][field]==actual['components']['schemas']['UserSave']['properties'][field]
    for value in (None,0,999999):
        Draft202012Validator(limits).validate({field:value})
    for value in (-1,1000000,1.5,True,'12'):
        assert not Draft202012Validator(limits).is_valid({field:value})
    checks+=9
assert not Draft202012Validator(limits).is_valid({})
assert not Draft202012Validator(limits).is_valid({'unknown':1})
checks+=2
# A 0-minute allowance selects a mode as strictly as a positive value.
user_schema=actual['components']['schemas']['UserSave']
for schema,base in [(limits,{}),(user_schema,{'name':'Voice example','email':'user@example.com'})]:
    check=Draft202012Validator(schema, format_checker=FormatChecker())
    for split in ('national_minutes','international_minutes'):
        for shared in (0,500):
            assert check.is_valid({**base,'combined_minutes':shared,split:None})
            assert check.is_valid({**base,'combined_minutes':None,split:shared})
            assert not check.is_valid({**base,'combined_minutes':shared,split:0})
            assert not check.is_valid({**base,'combined_minutes':shared,split:120})
            checks+=4
wizard=actual['paths']['/pbx/{domain_uuid}/user-wizard']['post']['requestBody']['content']['application/json']
validate=Draft202012Validator(wizard['schema'],format_checker=FormatChecker())
base={'request_uuid':wizard['example']['request_uuid'],'name':'Voice example'}
assert validate.is_valid(base)
assert validate.is_valid({**base,'combined_minutes':None})
assert validate.is_valid({**base,'combined_minutes':0})
assert not validate.is_valid({**base,'combined_minutes':500})
assert not validate.is_valid({**base,'combined_minutes':500,'email':''})
assert validate.is_valid({**base,'combined_minutes':500,'email':'user@example.com'})
checks+=6
for wrong in (-1,1000000,'500',True,0.5):
    assert not validate.is_valid({**wizard['example'],'combined_minutes':wrong})
    checks+=1
for method in ('get','post'):
    data=minutes[method]['responses']['200']['content']['application/json']['example']['data']
    balance=data['usage']['combined']
    assert data['combined_minutes']==500 and data['national_minutes'] is data['international_minutes'] is None
    assert balance['remaining_seconds']+balance['used_seconds']==60*data['combined_minutes']
    assert balance['in_use'] is False
    checks+=3
for action in ('phone-qr','credentials'):
    op=actual['paths']['/pbx/{domain_uuid}/actions/'+action]['post']
    assert op['x-required-scope']=='credentials:read'
    assert op['requestBody']['content']['application/json']['example']=={'number':'1000'}
    assert 'example' not in op['responses']['200']['content']['application/json']
    checks+=3
for name in ['app/pbx_api_docs/index.php','website/public/api-docs.html']:
    page=(root/name).read_text()
    for text in ('id="voice-500"','{"combined_minutes":500}','data.usage.combined','credentials:read','data.scopes','actions/credentials'):
        assert text in page,(name,text)
        checks+=1
assert 'post' not in actual['paths']['/tenants']
assert set(actual['components']['schemas']['KeyCreate']['properties']['scopes']['items']['enum'])==set(export.TENANT_SCOPES)
checks+=2
for name in ['app/tenant_services/index.php','app/pbx_setup/index.php','app/pbx_staff/index.php']:
    assert '<a href="/api-docs">API Documentation</a>' in (root/name).read_text();checks+=1
assert "['/api-docs', '/api-docs/index.php']" in (root/'public/index.php').read_text();checks+=1
print(f'PASS {checks} local tenant-reference schema, scope, parity and navigation controls; {len(actual["paths"])} paths')
