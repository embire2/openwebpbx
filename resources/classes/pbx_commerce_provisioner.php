<?php

/** A verified hosted subscription can apply only the platform's Default PBX template. */
final class pbx_commerce_provisioner extends pbx_tenants {
    public function __construct(private PDO $commerceDb, private string $templateId, private array $plan, private array $trunks, private array $numbers) {
        parent::__construct($commerceDb);
    }
    protected function allowed(string $name): bool { return $name === 'pbx_service_create'; }
    protected function managedHostedProvisioning(): bool { return true; }
    protected function managedHostedNumbers(): array { return $this->numbers; }

    public function template(string $id, bool $manage = false): array {
        if ($manage || $id !== $this->templateId) throw new DomainException('Default PBX is the hosted signup template.');
        // The catalogue template holds safe defaults. Credentials are injected
        // only in this verified subscription's provisioning transaction.
        $template = (new pbx_commerce_template($this->commerceDb))->template($id, true);
        if ($template['template_name'] !== 'Default PBX' || $template['tenant_uuid'] !== null)
            throw new RuntimeException('Default PBX template is unavailable.');
        $template['config']['extension_start']=200;
        $template['config']['extension_count']=$this->plan['extensions'];
        $template['config']['extension_limit']=$this->plan['extensions'];
        $template['config']['concurrent_calls']=max(10,$this->plan['extensions']*2+4);
        $template['config']['caller_id_number']=$this->numbers[0];
        $template['config']['trunks']=$this->trunks;
        $template['config']['rules']=[];
        $template['config']['settings']=[];
        return $template;
    }
}
