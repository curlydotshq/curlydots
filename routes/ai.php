<?php

use App\Mcp\CurlydotsServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp', CurlydotsServer::class)->middleware(['auth:sanctum', 'throttle:60,1']);
