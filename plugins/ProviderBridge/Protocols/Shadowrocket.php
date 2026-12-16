<?php

namespace Plugin\ProviderBridge\Protocols;

class Shadowrocket extends \App\Protocols\Shadowrocket
{
    public function __construct($user, $servers, $clientName = null, $clientVersion = null, $userAgent = null)
    {
        [$clientName, $clientVersion] = ClientInfo::restore($this->flags, $clientName, $clientVersion, $userAgent);
        parent::__construct($user, $servers, $clientName, $clientVersion, $userAgent);
    }
}
