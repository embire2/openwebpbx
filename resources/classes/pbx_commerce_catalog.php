<?php

/** The public offer, checkout price and native limits share this catalogue. */
final class pbx_commerce_catalog {
    private const OFFERS = [
        'free' => ['Free',0,1,1,10,1],
        'starter' => ['Starter',39900,2,2,100,1],
        'pro' => ['Pro',89900,5,1,500,1],
        'unlimited-10' => ['Unlimited 10',149900,10,1,null,1],
        'unlimited-20' => ['Unlimited 20',199900,20,1,null,2],
        'unlimited-50' => ['Unlimited 50',299900,50,1,null,3],
        'unlimited-100' => ['Unlimited 100',399900,100,1,null,4],
    ];

    public static function plan(string $code): array {
        if (!isset(self::OFFERS[$code])) throw new InvalidArgumentException('Choose an available PBX plan.');
        [$name,$price,$extensions,$numbers,$minutes,$concurrency] = self::OFFERS[$code];
        return [
            'code'=>$code, 'name'=>$name, 'currency'=>'ZAR', 'monthly_price_cents'=>$price,
            'extensions'=>$extensions, 'did_numbers'=>$numbers, 'south_africa_minutes'=>$minutes,
            'unlimited_south_africa_minutes'=>$minutes===null, 'outbound_concurrent'=>$concurrency,
            'billing_period_days'=>$price>0?30:null, 'minutes_are_signup_credit'=>$price===0,
            'features'=>'all', 'template'=>'Default PBX',
        ];
    }

    public static function all(): array {
        return array_map(self::plan(...), array_keys(self::OFFERS));
    }
}
