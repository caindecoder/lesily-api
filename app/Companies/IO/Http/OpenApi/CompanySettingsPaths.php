<?php

namespace App\Companies\IO\Http\OpenApi;

use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use App\Foundation\Http\OpenApi\ErrorEnvelope;
use App\Foundation\Http\OpenApi\ErrorResponses;

#[OA\Get(
    path: '/api/v1/companies/{companyId}/settings',
    operationId: 'getCompanySettings',
    security: [['sanctum' => []]],
    summary: 'Read each setting: the country\'s value, the company\'s own, and the one that applies.',
    tags: ['Companies'],
    parameters: [new OA\PathParameter(name: 'companyId', description: 'The company\'s id.', schema: new OA\Schema(type: 'string'))],
    responses: [
        new OA\Response(response: Response::HTTP_OK, description: 'The settings.', content: new OA\JsonContent(ref: '#/components/schemas/CompanySettings')),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, ref: ErrorResponses::COMPANY_NOT_FOUND),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Delete(
    path: '/api/v1/companies/{companyId}/settings/{setting}',
    operationId: 'resetCompanySetting',
    security: [['sanctum' => []]],
    summary: 'Drop the company\'s own value for a setting, so the country\'s applies again.',
    tags: ['Companies'],
    parameters: [
        new OA\PathParameter(name: 'companyId', description: 'The company\'s id.', schema: new OA\Schema(type: 'string')),
        new OA\PathParameter(name: 'setting', description: 'The setting to reset.', schema: new OA\Schema(type: 'string', enum: ['timezone', 'fiscal_year_start_month', 'working_days_per_week', 'default_work_hours_per_day'])),
    ],
    responses: [
        new OA\Response(response: Response::HTTP_NO_CONTENT, description: 'The setting follows the country again.'),
        new OA\Response(response: Response::HTTP_UNAUTHORIZED, ref: ErrorResponses::UNAUTHENTICATED),
        new OA\Response(response: Response::HTTP_FORBIDDEN, ref: ErrorResponses::COMPANY_REFUSED),
        new OA\Response(response: Response::HTTP_NOT_FOUND, description: 'The company or the setting named is unknown.', content: new OA\JsonContent(ref: ErrorEnvelope::REF)),
        new OA\Response(response: Response::HTTP_INTERNAL_SERVER_ERROR, ref: ErrorResponses::SERVER_ERROR),
    ],
)]
#[OA\Schema(
    schema: 'CompanySettings',
    required: ['data'],
    properties: [
        new OA\Property(
            property: 'data',
            required: ['country', 'settings'],
            properties: [
                new OA\Property(
                    property: 'country',
                    required: ['code', 'name'],
                    properties: [
                        new OA\Property(property: 'code', type: 'string'),
                        new OA\Property(property: 'name', type: 'string', nullable: true),
                    ],
                    type: 'object',
                ),
                new OA\Property(
                    property: 'settings',
                    required: ['timezone', 'currency', 'locale_default', 'fiscal_year_start_month', 'working_days_per_week', 'default_work_hours_per_day'],
                    properties: [
                        new OA\Property(property: 'timezone', ref: CompanySettingsPaths::TEXT_SETTING),
                        new OA\Property(property: 'currency', ref: CompanySettingsPaths::TEXT_SETTING),
                        new OA\Property(property: 'locale_default', ref: CompanySettingsPaths::TEXT_SETTING),
                        new OA\Property(property: 'fiscal_year_start_month', ref: CompanySettingsPaths::WHOLE_NUMBER_SETTING),
                        new OA\Property(property: 'working_days_per_week', ref: CompanySettingsPaths::WHOLE_NUMBER_SETTING),
                        new OA\Property(property: 'default_work_hours_per_day', ref: CompanySettingsPaths::NUMBER_SETTING),
                    ],
                    type: 'object',
                ),
            ],
            type: 'object',
        ),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'TextSetting',
    required: ['country_default', 'own_value', 'applies', 'is_following_country'],
    properties: [
        new OA\Property(property: 'country_default', type: 'string', nullable: true),
        new OA\Property(property: 'own_value', type: 'string', nullable: true),
        new OA\Property(property: 'applies', type: 'string', nullable: true),
        new OA\Property(property: 'is_following_country', type: 'boolean'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'WholeNumberSetting',
    required: ['country_default', 'own_value', 'applies', 'is_following_country'],
    properties: [
        new OA\Property(property: 'country_default', type: 'integer', nullable: true),
        new OA\Property(property: 'own_value', type: 'integer', nullable: true),
        new OA\Property(property: 'applies', type: 'integer', nullable: true),
        new OA\Property(property: 'is_following_country', type: 'boolean'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'NumberSetting',
    required: ['country_default', 'own_value', 'applies', 'is_following_country'],
    properties: [
        new OA\Property(property: 'country_default', type: 'number', nullable: true),
        new OA\Property(property: 'own_value', type: 'number', nullable: true),
        new OA\Property(property: 'applies', type: 'number', nullable: true),
        new OA\Property(property: 'is_following_country', type: 'boolean'),
    ],
    type: 'object',
)]
class CompanySettingsPaths
{
    public const string TEXT_SETTING = '#/components/schemas/TextSetting';

    public const string WHOLE_NUMBER_SETTING = '#/components/schemas/WholeNumberSetting';

    public const string NUMBER_SETTING = '#/components/schemas/NumberSetting';
}
