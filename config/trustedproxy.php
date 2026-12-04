<?php

return [
    // Configure only the reverse proxies that can reach this application.
    // "*" is supported for a private Docker network behind Dokploy/Traefik.
    'proxies' => env('OCS_TRUSTED_PROXIES'),
];
