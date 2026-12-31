<?php

namespace App\Foundation\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Info(
    version: '0.1.0',
    title: 'Lesily HRMS API',
    description: 'Laravel 13 API backend for the Lesily HRMS SaaS platform (FusionRealm). An OpenAPI 3.1 description emitted via L5-Swagger, read by Lesily staff on the console.',
)]
#[OA\Server(
    url: 'https://api.lesily.com',
    description: 'Production',
)]
#[OA\Server(
    url: 'https://api-staging.lesily.com',
    description: 'Staging',
)]
#[OA\SecurityScheme(
    securityScheme: 'sanctum',
    type: 'http',
    description: 'The token a sign-in returns, sent as a bearer token.',
    scheme: 'bearer',
)]
class LesilyApi {}
