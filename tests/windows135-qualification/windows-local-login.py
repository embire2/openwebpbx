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

origin, file, *schedule_test = sys.argv[1:]
parsed = urlsplit(origin)


def stage_failure(kind, value, trace):
    # Keep customer-style inputs and server output out of the receipt.
    lines=[]
    while trace:
        if trace.tb_frame.f_code.co_filename == stage_failure.__code__.co_filename:
            lines.append(trace.tb_lineno)
        trace=trace.tb_next
    failure={'lines':lines,'status':int(globals().get('status',0)),
             'type':kind.__name__ if kind in (KeyError,AssertionError,ValueError,TypeError,TimeoutError,IndexError,PermissionError,ConnectionError,ssl.SSLError) else 'other'}
    for key in ('page','reply','body','login'):
        text=globals().get(key,'')
        failure[key]=[word for word in ('Software Updates','Confirm automatic installation','Server update settings saved','form expired','Access denied','windows_auto_consent','save_instance','data-update-status','contact','not ready','Registration required','HTTP Error','HTTP Error 401.3','HTTP Error 500','IIS','username','OpenWeb PBX','windows_schedule_available','Install the Windows updater repair','download','up_to_date','ready','server_controls') if word in text]
    if 'result' in globals() and isinstance(result,dict):
        failure['installed_matches']=result.get('installed_version') in ('1.0.29','1.0.35')
    failure['path_ok']=parsed.hostname == 'openwebpbx-qa135.invalid'
    Path(file).with_name('form.safe.json').write_text(json.dumps(failure))
sys.excepthook=stage_failure
assert parsed.hostname == 'openwebpbx-qa135.invalid' and parsed.port == 18443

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
if schedule_test and schedule_test[0]=='original':
    assert status==200 and result['installed_version']=='1.0.29'
    assert 'server_controls' in result and 'name="windows_auto_consent"' not in page
    sys.exit(0)
if schedule_test and schedule_test[0]=='standalone':
    _,version=schedule_test
    assert version in {'1.0.29','1.0.35'} and status==200 and result['installed_version']==version
    assert 'server_controls' in result and 'data-update-schedule' in page
    assert 'name="windows_auto_consent"' in page and 'I authorize automatic installation' in page
    forms=[fields for _,fields in LoginForm(page).forms if fields.get('action')=='save_instance']
    assert len(forms)==1 and forms[0]['mode']=='download' and 'windows_auto_consent' not in forms[0]
    sys.exit(0)
if schedule_test:
    step,hour=schedule_test
    assert step in {'reject','approve'} and hour.isdecimal() and 0 <= int(hour) <= 23
    assert status == 200 and result['installed_version'] == '1.0.29' and 'server_controls' in result
    assert 'data-update-schedule' in page and 'name="windows_auto_consent"' in page
    def schedule_form(html):
        forms=[fields for _,fields in LoginForm(html).forms if fields.get('action')=='save_instance']
        assert len(forms)==1
        return forms[0]
    fields=schedule_form(page)
    assert fields['mode']=='download' and 'windows_auto_consent' not in fields
    fields.update(mode='automatic', maintenance_hour=hour, maintenance_duration='5')
    if step=='approve':
        fields['windows_auto_consent']='1'
    opener.addheaders.extend([('Referer', origin + '/app/pbx_updates/'), ('Origin', origin)])
    status,reply=request('/app/pbx_updates/',fields)
    if step=='reject':
        assert status==400 and 'Confirm automatic installation for this Windows server.' in reply
    else:
        assert status==200 and 'Server update settings saved.' in reply
        saved=schedule_form(reply)
        assert saved['mode']=='automatic' and saved['windows_auto_consent']=='1'
    sys.exit(0)

print('Software Updates',status,result.get('installed_version')=='1.0.35','server_controls' in result)
assert status == 200 and result['installed_version'] == '1.0.35' and 'server_controls' in result
print('Trusted HTTPS admission, ordinary authenticated Software Updates and installed release verified.')

status,body=request('/api-docs?format=openapi')
print('API status',status)
assert status == 200 and json.loads(body)['info']['version'] == '2.3.1'
status,_=request('/app/pbx_vc_recordings/share.php?token='+'f'*64)
print('Unknown recording',status)
assert status == 404
print('Tenant API reference and refusal of an unknown recording verified.')
