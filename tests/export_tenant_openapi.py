#!/usr/bin/env python3
"""Derive the tenant reference from the implemented administration API contract."""
from copy import deepcopy
import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
TENANT_SCOPES = ['pbx:read', 'pbx:write', 'calls:control', 'credentials:read',
                 'backups:read', 'backups:write', 'templates:read', 'templates:write', 'keys:manage']


def reference(source):
    spec = deepcopy(source)
    spec['info'] = {
        'title': 'OpenWeb PBX Tenant Administration API', 'version': source['info']['version'],
        'description': 'Manage one tenant and all its CloudPBX services. A tenant-wide key has a tenant_uuid and no domain_uuid. The API checks current account permissions and tenant/PBX availability for each administration request. This reference covers tenant operations and version discovery. Public hosted registration is documented at https://openwebpbx.com/api-docs. Full tenant administration never grants another tenant or server-wide settings.'}
    # The PHP download supplies the configured API origin, including on tenant aliases.
    spec['servers'] = [{'url': '/api/v2', 'description': 'Download /api-docs?format=openapi for this installation’s API address.'}]
    spec['paths'] = {}
    for path, methods in source['paths'].items():
        selected = {method: deepcopy(operation) for method, operation in methods.items()
                    if path == '/version' or operation.get('x-required-scope') in [*TENANT_SCOPES, 'any']}
        if selected:
            spec['paths'][path] = selected
    # Delegation from a full-tenant key is limited to this profile's nine scopes.
    spec['components']['schemas']['KeyCreate']['properties']['scopes']['items']['enum'] = TENANT_SCOPES
    spec['components']['securitySchemes'].pop('registrationToken', None)
    spec['x-tenant-admin-scopes'] = TENANT_SCOPES
    # Keep only schemas actually referenced by the selected operations.
    required = set()

    def references(value):
        if isinstance(value, dict):
            ref = value.get('$ref', '')
            if ref.startswith('#/components/schemas/'):
                name = ref.rsplit('/', 1)[1]
                if name not in required:
                    required.add(name)
                    references(spec['components']['schemas'][name])
            for item in value.values():
                references(item)
        elif isinstance(value, list):
            for item in value:
                references(item)
    references(spec['paths'])
    spec['components']['schemas'] = {name: schema for name, schema in spec['components']['schemas'].items() if name in required}
    return spec


if __name__ == '__main__':
    spec = reference(json.loads((ROOT / 'website/public/api-openapi-v2.json').read_text()))
    target = ROOT / 'app/pbx_api_docs/reference.json'
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(json.dumps(spec, indent=2, ensure_ascii=False) + '\n')
    print(f'Exported {len(spec["paths"])} tenant paths / {sum(len(v) for v in spec["paths"].values())} operations.')
