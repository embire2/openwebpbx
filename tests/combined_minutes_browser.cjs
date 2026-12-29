// Run with PHP and jsdom. PHP renders the actual editor and wizard against synthetic records.
'use strict';
const {JSDOM} = require(process.env.JSDOM_MODULE || 'jsdom');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const source = name => readFileSync(path.join(root, 'app/pbx_setup', name), 'utf8');

function fixture(type) {
  const html = execFileSync('php', ['-r', `
    require 'resources/classes/pbx_user_minutes.php';
    require 'resources/classes/pbx_user_wizard.php';
    function is_uuid($id){return false;}
    function uuid(){return 'e0dae471-1612-41c0-b895-8a83dd96752f';}
    class pbx_admin {
      function requireWizardAdmin():void {}
      function config():array {return ['departments'=>[]];}
      function nextExtension($config):string {return '1000';}
      function primarySummary():array {return [];}
      function extensionSettings():array {
        return ['usage'=>['combined'=>['remaining_seconds'=>29900,'used_seconds'=>100,'in_use'=>true]]];
      }
    }
    $admin=new pbx_admin;
    $view='users';
    $key='new';
    $_SESSION=['domain_uuid'=>uuid()];
    $csrf=static function(){};
    $departmentName=static fn($s)=>$s;
    $e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');
    $input=static function($n,$l,$v='',$t='text',$x='')use($e){echo '<label>'.$l.'<input type="'.$t.'" name="'.$n.'" value="'.$e($v).'" '.$x.'></label>';};
    $check=static function($n,$l,$v){echo '<label>'.$l.'<input type="checkbox" name="'.$n.'" '.($v?'checked':'').'></label>';};
    $select=static function($n,$l,$options,$v,$x=''){echo '<label>'.$l.'<select name="'.$n.'" '.$x.'>';foreach($options as $k=>$o)echo '<option value="'.$k.'" '.($v===$k?'selected':'').'>'.$o.'</option>';echo '</select></label>';};
    if($argv[1]==='wizard'){require 'app/pbx_setup/user-wizard.php';exit;}
    $showMinutes=true;
    $key='1000';
    $row=$argv[1]==='combined'?['combined_minutes'=>500]:['national_minutes'=>20,'international_minutes'=>0];
    echo '<form><button type="button" data-tab="minutes">Calling Minutes</button>';
    $input('email','Email','','email');
    require 'app/pbx_setup/user-minutes.php';
    echo '</form>';
  `, type], {encoding:'utf8', cwd:root});
  const {window} = new JSDOM(html, {url:'https://pbx.example.invalid/#minutes',runScripts:'outside-only'});
  window.eval(source('admin.js'));
  window.eval(source('user-wizard.js'));
  const form = window.document.querySelector('form');
  const fields = form.elements;
  function change(name,value) {
    const field=fields.namedItem(name);
    field.value=value;
    field.dispatchEvent(new window.Event('input',{bubbles:true}));
    field.dispatchEvent(new window.Event('change',{bubbles:true}));
  }
  return {fields, form, change, close:()=>window.close(), serialized:()=>Object.fromEntries(new window.FormData(form))};
}

{
  const {fields,form,change,serialized,close}=fixture('combined');
  assert.equal(fields.combined_minutes.value,'500');
  assert.equal(fields.email.required,true);
  assert.equal(fields.national_minutes_mode.disabled,true);
  assert.equal(fields.international_minutes_mode.disabled,true);
  assert.match(form.querySelector('[data-minute-usage]').textContent,/498 min 20 sec/);
  assert.deepEqual(serialized(),{email:'',combined_minutes_mode:'limited',combined_minutes:'500'});
  change('combined_minutes','0');
  assert.equal(fields.email.required,false);
  change('combined_minutes_mode','unlimited');
  assert.equal(fields.national_minutes_mode.disabled,false);
  assert.equal(form.querySelector('[data-minute-usage]').hidden,true);
  assert.equal(serialized().combined_minutes,undefined);
  close();
}
{
  const {fields,change,serialized,close}=fixture('split');
  assert.equal(serialized().national_minutes,'20');
  assert.equal(serialized().international_minutes,'0');
  change('combined_minutes_mode','limited');
  assert.equal(fields.combined_minutes.required,true);
  assert.equal(fields.combined_minutes.validity.valueMissing,true);
  change('combined_minutes','500');
  assert.equal(serialized().national_minutes,undefined);
  assert.equal(serialized().international_minutes,undefined);
  change('combined_minutes_mode','unlimited');
  assert.equal(serialized().national_minutes,'20');
  assert.equal(serialized().international_minutes,'0');
  close();
}
for(const [input,review] of [['','Unlimited'],['0','0'],['500','500']]) {
  const {fields,form,change,close}=fixture('wizard');
  change('name','Demo user');
  change('combined_minutes',input);
  assert.equal(fields.email.required,input==='500');
  if(input==='500') {
    assert.equal(fields.email.checkValidity(),false);
    change('email','user@example.invalid');
    assert.equal(fields.email.checkValidity(),true);
  }
  for(let i=0;i<3;i++) form.querySelector('[data-user-next]').click();
  assert.equal(form.querySelector('[data-user-review="combined_minutes"]').textContent,review);
  assert.equal(form.querySelector('[data-user-review="outgoing"]').textContent,'Default outbound rules');
  assert.equal(form.querySelector('[type="submit"]').hidden,false);
  close();
}
console.log('PASS shared/split user editor, balance, exclusive submission, wizard email and review checks.');
