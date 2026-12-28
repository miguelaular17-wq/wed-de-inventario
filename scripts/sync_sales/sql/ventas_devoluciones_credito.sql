-- Crédito de cada devolución y lo que todavía no se tomó de la nota.
-- Suite guarda esa nota en cuentas_cobrar con tipo_documento = DEV y tipo_cxc = NDC.
-- El monto de la nota puede ser toda la devolución; total_credito es solo la parte que quedó a crédito.
SELECT
    LTRIM(RTRIM(v.numero_documento)) AS numero_documento,
    CAST(CASE WHEN ISNULL(v.credito, 0) <> 0 THEN 1 ELSE 0 END AS bit) AS credito,
    ISNULL(v.total_credito, 0) AS total_credito_bs,
    ISNULL(v.total_credito_moneda2, 0) AS total_credito_usd,
    CASE
        WHEN ISNULL(v.credito, 0) = 0 OR cxf.saldo_actual_moneda2 IS NULL THEN NULL
        WHEN cxf.saldo_actual_moneda2 <= 0.009 THEN 0
        WHEN (
            cxf.saldo_actual_moneda2
            - CASE
                WHEN ISNULL(cxf.monto_neto_moneda2, 0) - ISNULL(v.total_credito_moneda2, 0) > 0
                    THEN ISNULL(cxf.monto_neto_moneda2, 0) - ISNULL(v.total_credito_moneda2, 0)
                ELSE 0
              END
        ) < 0 THEN 0
        WHEN (
            cxf.saldo_actual_moneda2
            - CASE
                WHEN ISNULL(cxf.monto_neto_moneda2, 0) - ISNULL(v.total_credito_moneda2, 0) > 0
                    THEN ISNULL(cxf.monto_neto_moneda2, 0) - ISNULL(v.total_credito_moneda2, 0)
                ELSE 0
              END
        ) > ISNULL(v.total_credito_moneda2, 0) THEN ISNULL(v.total_credito_moneda2, 0)
        ELSE
            cxf.saldo_actual_moneda2
            - CASE
                WHEN ISNULL(cxf.monto_neto_moneda2, 0) - ISNULL(v.total_credito_moneda2, 0) > 0
                    THEN ISNULL(cxf.monto_neto_moneda2, 0) - ISNULL(v.total_credito_moneda2, 0)
                ELSE 0
              END
    END AS saldo_credito_usd,
    NULLIF(LTRIM(RTRIM(v.autorizado_credito)), '') AS autorizado_credito,
    ISNULL(nota.monto_neto, 0) AS nota_credito_bs,
    ISNULL(nota.monto_neto_moneda2, 0) AS nota_credito_usd,
    CASE
        WHEN nota.id IS NULL THEN 'SIN_NOTA'
        ELSE LTRIM(RTRIM(nota.estado))
    END AS nota_credito_estado
FROM documentos_venta v WITH (NOLOCK)
OUTER APPLY (
    SELECT TOP 1 cc.saldo_actual_moneda2, cc.monto_neto_moneda2
    FROM cuentas_cobrar cc WITH (NOLOCK)
    WHERE cc.tipo_documento = 'DEV'
      AND cc.numero_documento = v.numero_documento
      AND cc.tipo_cxc = 'NDC'
    ORDER BY cc.id
) cxf
OUTER APPLY (
    -- La nota de la devolución existe aunque credito sea 0.
    -- PENDIENTE: quedó con el cliente. PROCESADO_DEV: se liquidó la devolución.
    SELECT TOP 1 cc.id, cc.monto_neto, cc.monto_neto_moneda2, cc.estado
    FROM cuentas_cobrar cc WITH (NOLOCK)
    WHERE cc.tipo_documento = 'DEV'
      AND cc.numero_documento = v.numero_documento
      AND cc.tipo_cxc = 'NDC'
    ORDER BY cc.id
) nota
WHERE v.tipo_documento = 'DEV'
  AND LOWER(LTRIM(RTRIM(v.estado))) = 'registrado';
