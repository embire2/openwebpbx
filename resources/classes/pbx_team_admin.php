<?php

/** The hosted Team Admin add-on uses explicit billing approval and PBX-scoped orders. */
class pbx_team_admin {
    public const PRICE_CENTS = 1000;
    public const CURRENCY = 'USD';
    public const MINIMUM_SEATS = 2;
    public const FEATURES = [
        'extensions' => 'Extensions',
        'receptionists' => 'IVR / Digital Receptionist',
        'queues' => 'Call Queues',
        'meetings' => 'Web Conferencing',
        'ring-groups' => 'Ring Groups',
        'voicemail' => 'Voicemail for All Extensions',
        'call-forwarding' => 'Call Forwarding',
        'contacts-and-history' => 'Contacts & Call History',
        'office-hours' => 'Office Hours Routing',
        'call-recording' => 'Call Recording',
    ];

    private PDO $db;
    private pbx_access_keys $permissions;

    public function __construct(?PDO $db = null) {
        $this->db = $db ?? database::new()->db;
        $this->permissions = new pbx_access_keys($this->db);
    }

    private function query(string $sql, array $params = []): PDOStatement {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private function actor(): string {
        $actor = $_SESSION['user_uuid'] ?? '';
        if (empty($_SESSION['authorized']) || !is_string($actor) || !is_uuid($actor)) {
            throw new pbx_api_access_denied('PBX administrator access is required.');
        }
        return $actor;
    }

    public function operator(): bool {
        $actor = $_SESSION['user_uuid'] ?? '';
        return !empty($_SESSION['authorized']) && is_string($actor)
            && $this->permissions->instance($actor) && $this->permissions->grant($actor, 'pbx_reseller_manage');
    }

    private function service(string $domain, string $actor, bool $readOnly = false): array {
        if (!is_uuid($domain)) {
            throw new InvalidArgumentException('Choose an existing PBX.');
        }
        $row = $this->query(
            "select d.domain_uuid,t.tenant_uuid,t.enabled from v_domains d
             left join v_pbx_services s using(domain_uuid) left join v_pbx_tenants t using(tenant_uuid)
             where d.domain_uuid=? and d.domain_enabled",
            [$domain]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['tenant_uuid'] && !$row['enabled'])) {
            throw new pbx_api_access_denied('This PBX is unavailable.');
        }
        $managesBilling = $this->operator() || ($row['tenant_uuid'] && $this->permissions->grant($actor, 'pbx_service_view')
            && $this->permissions->tenantOwned($actor, $row['tenant_uuid']));
        if (!$managesBilling && (!$readOnly || !$this->permissions->domainAdmin($actor, $domain))) {
            throw new pbx_api_access_denied('Only the tenant owner or its billing administrator can make this change.');
        }
        return ['domain_uuid' => $domain, 'tenant_uuid' => $row['tenant_uuid'], 'can_manage_billing' => $managesBilling];
    }

    private function eligibility(array $service, bool $lock = false): array {
        // Lock the assigned allowance first, using the same order as resource approval.
        $allowance = $this->query(
            'select plan_uuid,extension_limit,extra_extensions,billable,restore_hold from v_pbx_service_entitlements where domain_uuid=?'.($lock ? ' for update' : ''),
            [$service['domain_uuid']]
        )->fetch(PDO::FETCH_ASSOC);
        $hosted = (bool)$this->query('select hosted from v_pbx_reseller_settings where singleton'.($lock ? ' for share' : ''))->fetchColumn();
        $tier = $allowance && $allowance['plan_uuid'] ? $this->query(
            'select team_tier from v_pbx_resource_plans where plan_uuid=?'.($lock ? ' for share' : ''),
            [$allowance['plan_uuid']]
        )->fetchColumn() : null;
        $tier = in_array($tier, ['standard', 'premium'], true) ? $tier : null;
        $billable = $hosted && $service['tenant_uuid'] && $allowance && $allowance['billable'];
        $seats = $billable && $tier ? (int)$allowance['extension_limit'] + (int)$allowance['extra_extensions'] : 0;
        $reason = null;
        if (!$hosted) {
            $reason = 'The paid Team Admin add-on is for hosted PBXs.';
        } elseif (!$billable || !$tier) {
            $reason = 'Ask your provider to assign a hosted Standard or Premium Team seat package to this PBX.';
        } elseif ($seats < self::MINIMUM_SEATS) {
            $reason = 'This PBX needs at least two allocated Standard or Premium Team seats.';
        }
        return ['hosted' => $hosted, 'team_tier' => $tier, 'eligible_seats' => $seats, 'eligible' => $reason === null,
            'reason' => $reason, 'restore_in_progress' => !empty($allowance['restore_hold'])];
    }

    private function publicOrder(array $order): array {
        $result = array_intersect_key($order, array_flip([
            'request_uuid', 'team_tier', 'eligible_seats', 'monthly_amount_cents', 'currency',
            'status', 'created_at', 'approved_at', 'cancelled_at',
        ]));
        $result['created_by_current_user'] = $order['requested_by'] === ($_SESSION['user_uuid'] ?? null);
        return $result;
    }

    public function status(string $domain): array {
        $service = $this->service($domain, $this->actor(), true);
        $eligibility = $this->eligibility($service);
        $order = $this->query(
            "select * from v_pbx_team_admin_orders where domain_uuid=?
             order by (status in ('pending','approved')) desc,created_at desc,request_uuid desc limit 1",
            [$domain]
        )->fetch(PDO::FETCH_ASSOC);
        $state = $order['status'] ?? 'none';
        return $eligibility + [
            'monthly_amount_cents' => self::PRICE_CENTS,
            'currency' => self::CURRENCY,
            'seats_billed_separately' => true,
            'minimum_seats' => self::MINIMUM_SEATS,
            'billing_method' => 'provider_arranged',
            'active' => $state === 'approved' && $eligibility['eligible'],
            'can_request' => $service['can_manage_billing'] && $eligibility['eligible'] && !$eligibility['restore_in_progress']
                && !in_array($state, ['approved', 'pending'], true),
            'can_cancel_request' => $service['can_manage_billing'] && $state === 'pending'
                && $order['requested_by'] === $_SESSION['user_uuid'] && !$eligibility['restore_in_progress'],
            'can_decide' => $service['can_manage_billing'] && $this->operator(),
            'order' => $order ? $this->publicOrder($order) : null,
            'features' => self::FEATURES,
        ];
    }

    /** Serializes enrollment transitions without locking or changing call routing. */
    private function transaction(string $domain, callable $change): array {
        if (!is_uuid($domain)) {
            throw new InvalidArgumentException('Choose an existing PBX.');
        }
        $actor = $this->actor();
        $this->db->beginTransaction();
        try {
            $this->query("select pg_advisory_xact_lock(hashtextextended('openweb-team-admin:'||?::text,0))", [$domain]);
            $result = $change($this->service($domain, $actor), $actor);
            $this->db->commit();
            return $this->publicOrder($result);
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function audit(string $event, array $service, string $actor, array $order): void {
        $this->query(
            'insert into v_pbx_reseller_audit(event_uuid,actor_uuid,domain_uuid,tenant_uuid,event_type,details) values(?,?,?,?,?,?::jsonb)',
            [uuid(), $actor, $service['domain_uuid'], $service['tenant_uuid'], $event, json_encode([
                'request_uuid' => $order['request_uuid'], 'monthly_amount_cents' => (int)$order['monthly_amount_cents'], 'currency' => $order['currency'],
            ], JSON_THROW_ON_ERROR)]
        );
    }

    private function requireEligibility(array $eligibility): void {
        if ($eligibility['restore_in_progress']) {
            throw new DomainException('A backup restore is in progress. Try again when it finishes.');
        }
        if (!$eligibility['eligible']) {
            throw new DomainException($eligibility['reason']);
        }
    }

    public function request(string $domain, array $input): array {
        $key = $input['idempotency_key'] ?? '';
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{8,100}$/D', $key)) {
            throw new InvalidArgumentException('Supply a request reference of 8 to 100 letters, numbers, hyphens or underscores.');
        }
        return $this->transaction($domain, function (array $service, string $actor) use ($domain, $key): array {
            $prior = $this->query('select * from v_pbx_team_admin_orders where domain_uuid=? and idempotency_key=?', [$domain, $key])->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                if ($prior['requested_by'] !== $actor) {
                    throw new DomainException('This reference was already used for another request.');
                }
                return $prior;
            }
            $eligibility = $this->eligibility($service, true);
            $this->requireEligibility($eligibility);
            if ($this->query("select 1 from v_pbx_team_admin_orders where domain_uuid=? and status in ('pending','approved')", [$domain])->fetchColumn()) {
                throw new DomainException('This PBX already has a pending or approved Team Admin request.');
            }
            $order = $this->query(
                'insert into v_pbx_team_admin_orders(request_uuid,domain_uuid,requested_by,idempotency_key,team_tier,eligible_seats,monthly_amount_cents,currency)
                 values(?,?,?,?,?,?,?,?) returning *',
                [uuid(), $domain, $actor, $key, $eligibility['team_tier'], $eligibility['eligible_seats'], self::PRICE_CENTS, self::CURRENCY]
            )->fetch(PDO::FETCH_ASSOC);
            $this->audit('team_admin_requested', $service, $actor, $order);
            return $order;
        });
    }

    public function cancel(string $domain, array $input): array {
        return $this->change($domain, $input, false, false);
    }

    public function decide(string $domain, array $input): array {
        if (!$this->operator()) {
            throw new pbx_api_access_denied('Only the instance billing administrator can decide this request.');
        }
        $decision = $input['decision'] ?? '';
        if (!in_array($decision, ['approve', 'cancel'], true)) {
            throw new InvalidArgumentException('Choose approval or cancellation.');
        }
        $approve = $decision === 'approve';
        if ($approve && !in_array($input['billing_arranged'] ?? null, [true, '1'], true)) {
            throw new InvalidArgumentException('Confirm that billing has been arranged before approving this add-on.');
        }
        return $this->change($domain, $input, $approve, true);
    }

    private function change(string $domain, array $input, bool $approve, bool $operator): array {
        $request = $input['request_uuid'] ?? '';
        if (!is_string($request) || !is_uuid($request)) {
            throw new InvalidArgumentException('Choose an existing Team Admin request.');
        }
        return $this->transaction($domain, function (array $service, string $actor) use ($domain, $request, $approve, $operator): array {
            $order = $this->query('select * from v_pbx_team_admin_orders where request_uuid=? and domain_uuid=? for update', [$request, $domain])->fetch(PDO::FETCH_ASSOC);
            if (!$order) {
                throw new OutOfBoundsException('This Team Admin request is unavailable.');
            }
            if (!$operator && $order['requested_by'] !== $actor) {
                throw new pbx_api_access_denied('Only the requester can cancel this pending request.');
            }
            $desired = $approve ? 'approved' : 'cancelled';
            if ($order['status'] === $desired) {
                return $order;
            }
            if ($order['status'] !== 'pending' && !($operator && !$approve && $order['status'] === 'approved')) {
                throw new DomainException('This request has already been completed. Contact your provider about an approved add-on.');
            }
            $eligibility = $this->eligibility($service, true);
            if ($eligibility['restore_in_progress']) {
                throw new DomainException('A backup restore is in progress. Try again when it finishes.');
            }
            if ($approve) {
                $this->requireEligibility($eligibility);
                $order = $this->query(
                    "update v_pbx_team_admin_orders set status='approved',approved_by=?,approved_at=now() where request_uuid=? returning *",
                    [$actor, $request]
                )->fetch(PDO::FETCH_ASSOC);
            } else {
                $order = $this->query(
                    "update v_pbx_team_admin_orders set status='cancelled',cancelled_by=?,cancelled_at=now() where request_uuid=? returning *",
                    [$actor, $request]
                )->fetch(PDO::FETCH_ASSOC);
            }
            $this->audit($approve ? 'team_admin_approved' : 'team_admin_cancelled', $service, $actor, $order);
            return $order;
        });
    }
}
