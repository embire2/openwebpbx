from html.parser import HTMLParser
from http.cookiejar import CookieJar
import json
from pathlib import Path
import socket
import ssl
import sys
from urllib.error import HTTPError
from urllib.parse import urlencode,urljoin,urlsplit
import urllib.request

origin, file = sys.argv[1:]
parsed = urlsplit(origin)
assert parsed.hostname == 'openwebpbx-qa139.invalid' and parsed.port == 18443

class LoginForm(HTMLParser):
    def __init__(self, html):
        super().__init__()
        self.forms = []
        self.current = None
        self.feed(html)

    def handle_starttag(self, tag, attrs):
        values = dict(attrs)
        if tag == 'form':
            self.current = {}
            self.forms.append((values.get('action', ''), self.current))
        elif tag == 'input' and self.current is not None and values.get('name'):
            if values.get('type') in {'checkbox','radio','submit'} and 'checked' not in values:
                return
            self.current[values['name']] = values.get('value', '')

    def handle_endtag(self, tag):
        if tag == 'form':
            self.current = None

class LocalRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,req,fp,code,msg,headers,newurl):
        assert urlsplit(newurl).netloc == parsed.netloc and urlsplit(newurl).scheme == 'https'
        return super().redirect_request(req,fp,code,msg,headers,newurl)

lookup=socket.getaddrinfo

def local_lookup(host, port, *args, **kwargs):
    assert host == parsed.hostname and port == parsed.port
    return lookup('127.0.0.1',port,*args,**kwargs)

socket.getaddrinfo=local_lookup
opener=urllib.request.build_opener(urllib.request.ProxyHandler({}),
    urllib.request.HTTPCookieProcessor(CookieJar()),
    urllib.request.HTTPSHandler(context=ssl.create_default_context()),LocalRedirect())

def request(path, values=None):
    url=urljoin(origin+'/',path)
    assert urlsplit(url).netloc == parsed.netloc and urlsplit(url).scheme == 'https'
    try:
        response=opener.open(url,None if values is None else urlencode(values).encode(),timeout=20)
    except HTTPError as error:
        response=error
    with response:
        body=response.read(2*1024**2).decode('utf-8')
        return response.code,body

# Confirm the actual IIS rewrite and the public API contract without any session.
status,body=request('/api-docs?format=openapi')
assert status == 200
spec=json.loads(body)
assert spec['info']['version'] == '2.8.0'
paths=spec['paths']
wizard=paths['/pbx/{domain_uuid}/user-wizard']
assert wizard['get']['x-required-scope'] == 'pbx:read'
assert wizard['post']['x-required-scope'] == 'pbx:write'
assert paths['/pbx/{domain_uuid}/actions/credentials']['post']['x-required-scope'] == 'credentials:read'
for endpoint in [wizard, paths['/pbx/{domain_uuid}/extension-minutes/{number}']]:
    body=endpoint['post']['requestBody']['content']['application/json']
    assert body['example']['combined_minutes'] == 500
    field=body['schema']['properties']['combined_minutes']
    assert 'integer' in field['type'] and field['minimum'] == 0
assert {'did_mode','preferred_did','voicemail_enabled','voicemail_email'} <= set(wizard['post']['requestBody']['content']['application/json']['schema']['properties'])
status,page=request('/api-docs')
assert status == 200 and all(fragment in page for fragment in ['2.8.0','User Setup Wizard','Voice 500','combined_minutes','credentials:read'])
print('Public tenant API reference, wizard and shared allowance verified.')

secret=json.loads(Path(file).read_text(encoding='utf-8-sig'))
status,login=request('/login.php')
assert status == 200
forms=[(action,fields) for action,fields in LoginForm(login).forms if {'username','password'} <= set(fields)]
assert len(forms) == 1
action,fields=forms[0]
status,_=request(action or '/login.php',fields | {'username':secret['email'],'password':secret['password']})
assert status in {200,403}
status,page=request('/app/pbx_updates/')
assert status == 200 and 'Software Updates' in page and 'data-update-status' in page
status,body=request('/app/pbx_updates/status.php')
result=json.loads(body)
print('Software Updates',status,result.get('installed_version')=='1.0.39','server_controls' in result)
assert status == 200 and result['installed_version'] == '1.0.39' and 'server_controls' in result
print('Trusted HTTPS admission, ordinary authenticated Software Updates and installed release verified.')

status,_=request('/app/pbx_vc_recordings/share.php?token='+'f'*64)
print('Unknown recording',status)
assert status == 404
print('Refusal of an unknown recording verified.')
