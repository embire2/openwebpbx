<?php
require_once dirname(__DIR__,2).'/resources/require.php';
require_once PROJECT_ROOT.'/resources/check_auth.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
try{
    $hotelPhone=new pbx_hotel_phone;
    $choices=$hotelPhone->phoneChoices();
    $hotelSettings=$hotelPhone->settings();
}catch(Throwable){
    http_response_code(403);
    exit('Hotel phone settings require access to an active PBX.');
}

$page='/app/pbx_setup/hotel-phone-settings.php';
$error='';
$saved=($_SESSION['openweb_hotel_phone_saved']??false)===true;
unset($_SESSION['openweb_hotel_phone_saved']);
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        if(!(new token)->validate($page)){http_response_code(403);throw new InvalidArgumentException('Refresh this page and submit the settings again.');}
        $hotelPhone->save($_POST);
        $_SESSION['openweb_hotel_phone_saved']=true;
        header('Location: '.$page, true, 303);
        exit;
    }catch(InvalidArgumentException $exception){$error=$exception->getMessage();}
    catch(Throwable){$error='The settings could not be saved. Try again.';}
}

$document['title']='Hotel phone settings';
require_once PROJECT_ROOT.'/resources/header.php';
$e=static fn(string $value): string=>htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$token=(new token)->create($page);
?>
<link rel="stylesheet" href="/app/pbx_setup/setup.css?v=5">
<main class="pbx-setup">
  <header class="setup-heading">
    <h1>Hotel phone settings</h1>
    <a class="setup-button" href="/app/pbx_setup/?view=hotel">Hotel Services</a>
  </header>
  <?php if($error!==''): ?><p role="alert" class="setup-message error"><?= $e($error) ?></p><?php endif; ?>
  <?php if($saved): ?><p role="status" class="setup-message">Hotel phone settings saved.</p><?php endif; ?>
  <section class="setup-card">
    <form method="post" class="setup-form">
      <input type="hidden" name="<?= $e($token['name']) ?>" value="<?= $e($token['hash']) ?>">
      <p>Choose an unused code beginning with <strong>*88</strong> and enter three more digits. Leave a code blank to turn off that menu.</p>
      <div class="setup-fields">
        <label>Guest wake-up code
          <input name="wake_code" type="tel" pattern="[*]88[0-9]{3}" maxlength="6" value="<?= $e($hotelSettings['wake_code']) ?>" placeholder="*88001">
        </label>
        <label>Housekeeping code
          <input name="housekeeping_code" type="tel" pattern="[*]88[0-9]{3}" maxlength="6" value="<?= $e($hotelSettings['housekeeping_code']) ?>" placeholder="*88002">
        </label>
      </div>
      <p>Checked-in guests can set, hear or cancel their room’s wake-up call. The menu uses the PBX’s local timezone.</p>
      <fieldset>
        <legend>Phones allowed to update housekeeping status</legend>
        <p>Select the staff phones permitted to update any room in this PBX.</p>
        <?php if(!$choices): ?><p>Add an enabled staff extension to choose a phone.</p><?php endif; ?>
        <div class="admin-members">
          <?php foreach($choices as $id=>$phone): ?>
            <label class="setup-check-label"><input type="checkbox" name="housekeeping_phones[]" value="<?= $e($id) ?>" <?= in_array($id,$hotelSettings['phones'],true)?'checked':'' ?>>
              <span><?= $e($phone['label']) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <button class="setup-button primary" type="submit">Save</button>
    </form>
  </section>
</main>
<?php require_once PROJECT_ROOT.'/resources/footer.php'; ?>
