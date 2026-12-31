<?php

return [
    /*
    | Proxies whose X-Forwarded-* headers are believed: the ingress or load balancer
    | that terminates TLS in front of the application, as comma separated IP
    | addresses or CIDR ranges. Without it the application sees every request as
    | plain HTTP, and team AI provider keys are refused in production
    | (config/ai_credentials.php). Use "*" only when nothing but that proxy can
    | reach the application.
    */
    'proxies' => env('TRUSTED_PROXIES'),
];
