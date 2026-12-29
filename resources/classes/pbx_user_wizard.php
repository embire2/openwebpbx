<?php
/** One contract for the Admin form and the scoped PBX API. No carrier credentials in the web process. */
final class pbx_user_wizard {
    private const DEFAULTS=[
        'name'=>'','number'=>'','email'=>'','mobile'=>'','department'=>'','timeout'=>20,
        'voicemail_enabled'=>true,'voicemail_email'=>'None','send_welcome'=>false,
        'did_mode'=>'none','preferred_did'=>'','request_uuid'=>'','combined_minutes'=>null
    ];

    public function __construct(private pbx_admin $admin) {}

    public function options(): array {
        $this->admin->requireWizardAdmin();
        $config=$this->admin->config();
        $departments=[];
        foreach($config['departments']??[] as $row)
            $departments[]=['number'=>(string)$row['number'],'name'=>(string)$row['name']];
        $primary=$this->admin->primarySummary();
        try{$suggested=$this->admin->nextExtension($config);}
        catch(InvalidArgumentException){$suggested='';} // An explicit number in another range may still be free.
        return ['suggested_number'=>$suggested,'departments'=>$departments,'available_087'=>$primary['numbers']??[],
            'porta_available'=>!empty($primary['enabled']),'request_uuid'=>uuid()];
    }

    public function createFromForm(array $post): array {
        // Ignore the dynamic CSRF field and never forward classic editor settings.
        $input=array_intersect_key($post,self::DEFAULTS);
        foreach(['voicemail_enabled','send_welcome'] as $flag){
            if(isset($input[$flag])&&$input[$flag]!=='1')throw new InvalidArgumentException('Choose a valid user setting.');
            $input[$flag]=isset($input[$flag]);
        }
        if(!is_string($input['timeout']??null)||!preg_match('/^[1-9][0-9]{0,2}$/D',$input['timeout']))
            throw new InvalidArgumentException('Enter a ring time between 1 and 600 seconds.');
        $input['timeout']=(int)$input['timeout'];
        if(($input['preferred_did']??null)==='')unset($input['preferred_did']);
        if(($input['combined_minutes']??'')==='')unset($input['combined_minutes']);
        else {
            if(!is_string($input['combined_minutes'])||!preg_match('/^[0-9]{1,6}$/D',$input['combined_minutes']))
                throw new InvalidArgumentException('Enter a whole number of combined minutes from 0 to 999999.');
            $input['combined_minutes']=(int)$input['combined_minutes'];
        }
        return $this->create($input);
    }

    public static function validated(array $input): array {
        if(array_diff_key($input,self::DEFAULTS))throw new InvalidArgumentException('Unsupported setup field.');
        $in=array_replace(self::DEFAULTS,$input);
        foreach(self::DEFAULTS as $field=>$default){
            if($field==='combined_minutes'){
                // Keep the original request fingerprint when the optional cap is absent.
                if($in[$field]===null)unset($in[$field]);
                elseif(!is_int($in[$field])||$in[$field]<0||$in[$field]>pbx_user_minutes::MAX)
                    throw new InvalidArgumentException('Enter a whole number of combined minutes from 0 to 999999.');
                continue;
            }
            if(gettype($in[$field])!==gettype($default))throw new InvalidArgumentException('Check the supplied user settings.');
            if(is_string($default))$in[$field]=trim($in[$field]);
        }
        if($in['name']===''||strlen($in['request_uuid'])!==36||!is_uuid($in['request_uuid']))throw new InvalidArgumentException('Enter a name and use a unique request UUID.');
        $in['request_uuid']=strtolower($in['request_uuid']);
        if(!in_array($in['did_mode'],['none','auto','select'],true)||
            ($in['did_mode']!=='select'&&array_key_exists('preferred_did',$input)))
            throw new InvalidArgumentException('Choose how to assign the incoming number.');
        if($in['did_mode']==='select')$in['preferred_did']=pbx_porta_primary::normalize($in['preferred_did']);
        else unset($in['preferred_did']);
        if(!$in['voicemail_enabled']&&$in['voicemail_email']!=='None')
            throw new InvalidArgumentException('Enable voicemail before requesting voicemail email.');
        if(!empty($in['combined_minutes'])&&!filter_var($in['email'],FILTER_VALIDATE_EMAIL))
            throw new InvalidArgumentException('Enter a valid user email address for calling minute alerts.');
        if(($in['send_welcome']||$in['voicemail_email']!=='None')&&!filter_var($in['email'],FILTER_VALIDATE_EMAIL))
            throw new InvalidArgumentException('Enter a valid user email address for delivery.');

        return $in;
    }

    public function create(array $input): array {
        $result=$this->admin->createWizardUser($input);
        $number=$result['number'];
        $result['provisioning']=[
            'steps'=>[
                'Install OpenWebPBX Free Phone on the user’s phone.',
                "In Admin, open Phone Provisioning for extension $number, choose Connect Android App and select Show QR code.",
                'Choose Scan QR code in Free Phone, scan the private code and tap Connect. The server address is included.',
                "Check that the phone connects as $number and make a test call to the extension."
            ],
            'qr_path'=>'/pbx/'.$_SESSION['domain_uuid'].'/actions/phone-qr'
        ];
        return $result;
    }
}
