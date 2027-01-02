# Breaking changes openapi-diff allows

- POST /api/v1/auth/2fa/enable added the new required `header` request parameter `X-Company-Context`. Why: the API has always required it; the description was wrong (OA46, OA47). Remove when: the DSAR increment (PROC-openapi-surface-inert-inc-6) deletes this file and the err-ignore input.
- POST /api/v1/auth/2fa/confirm added the new required `header` request parameter `X-Company-Context`. Why: the API has always required it; the description was wrong (OA46, OA47). Remove when: the DSAR increment (PROC-openapi-surface-inert-inc-6) deletes this file and the err-ignore input.
