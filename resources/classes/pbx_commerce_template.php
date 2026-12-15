<?php

/** Template installation uses the standard encrypted template store. */
final class pbx_commerce_template extends pbx_tenants {
    protected function allowed(string $name): bool {
        return in_array($name,['pbx_tenant_manage','pbx_template_manage'],true);
    }
}
