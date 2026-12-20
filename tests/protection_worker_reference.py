"""Reconstruct the shared worker at the time of the Windows admission tests.

Only the historical whole-file comparison uses these bytes. Run the lock,
forwarding and restore tests against the real source from the checkout.
"""
import hashlib


def admission_reference(source):
    # Review any new change to the shared worker before updating the fixture.
    # Debian 1.0.35 has the worker from bd0845d3c.
    if hashlib.sha256(source.encode()).hexdigest() != '7f8ec865c7ca71798d7c725695b4f4b5f99da37608de14a5c88da539baffbafb':
        raise AssertionError('Review changes to the shared protection worker')

    recording_filter = """    if os.name != 'nt':
        paths = {path for path in paths if not full.vc_recording_path(path, full.MEDIA['recordings'])}
"""
    hosted_recovery = """    if (full.query(settings, "select to_regclass('v_pbx_commerce_subscriptions') is not null") == 't'
            and full.query(settings, 'select exists(select 1 from v_pbx_commerce_subscriptions where tenant_uuid='
                           + full.literal(tenant) + ')') == 't'):
        raise full.BackupError('The hosting operator manages recovery for this hosted plan.')
"""
    greeting_default = """        if table=='v_pbx_greetings':
            records=[{'voice_key':'keoma',**row} for row in records]
            records="""
    previous = source.replace(recording_filter, '', 1).replace(hosted_recovery, '', 2)
    previous = previous.replace(greeting_default, "        if table=='v_pbx_greetings':records=", 1)
    # The reconstructed module must still match 85ea07dfb byte for byte.
    if hashlib.sha256(previous.encode()).hexdigest() != '0073726a8028c553dc640765ffdf810e6a5a9bc49670c60adb7c5f0665d9915b':
        raise AssertionError('Unexpected difference outside the three reviewed tenant backup changes')
    return previous
