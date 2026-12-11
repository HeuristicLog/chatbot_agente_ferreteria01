import React, { useEffect, useState } from 'react';
import {
  Alert,
  AlertTitle,
  Avatar,
  Box,
  Card,
  CardContent,
  Chip,
  Grid,
  LinearProgress,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  Typography,
} from '@mui/material';
import SavingsOutlinedIcon from '@mui/icons-material/SavingsOutlined';
import AttachMoneyOutlinedIcon from '@mui/icons-material/AttachMoneyOutlined';
import SendOutlinedIcon from '@mui/icons-material/SendOutlined';
import CloudQueueOutlinedIcon from '@mui/icons-material/CloudQueueOutlined';
import CreditCardOutlinedIcon from '@mui/icons-material/CreditCardOutlined';
import { apiRequest } from '../api/client';

export const UsageBillingTab: React.FC = () => {
  const [usage, setUsage] = useState<any>(null);

  useEffect(() => {
    apiRequest<any>('/meta/usage').then((r) => r.success && setUsage(r.data));
  }, []);

  if (!usage) {
    return <Typography color="text.secondary">Cargando métricas de consumo y costos...</Typography>;
  }

  const freePct = Math.min(100, Math.round((usage.free_service_used / Math.max(1, usage.free_service_limit)) * 100));

  return (
    <Stack spacing={3}>
      {usage.billing_model?.card_alert_131042 ? (
        <Alert severity="error">
          <AlertTitle>Alerta de Facturación en Meta (Error 131042)</AlertTitle>
          Se detectó un fallo con el método de pago en Meta Business Manager. Actualiza tu tarjeta en Meta para evitar
          bloqueos de envío.
        </Alert>
      ) : (
        <Alert severity="info" icon={<CreditCardOutlinedIcon />}>
          <AlertTitle>Modelo Tech Provider — Pago Directo a Meta (Sin riesgo financiero)</AlertTitle>
          {usage.billing_model?.explanation} Tarifas de referencia: <strong>{usage.region}</strong>.
        </Alert>
      )}

      <Grid container spacing={2.5}>
        <Grid size={{ xs: 12, sm: 6, lg: 3 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Stack direction="row" justifyContent="space-between" alignItems="flex-start">
                <Box>
                  <Typography variant="caption" color="text.secondary" fontWeight={600}>
                    CUOTA GRATIS (SERVICIO)
                  </Typography>
                  <Typography variant="h5" fontWeight={800} sx={{ mt: 0.5 }}>
                    {usage.free_service_used} / {usage.free_service_limit}
                  </Typography>
                  <Typography variant="caption" color="success.main">
                    {usage.free_service_remaining} gratis disponibles
                  </Typography>
                </Box>
                <Avatar sx={{ bgcolor: '#DCFCE7', color: '#15803D' }}>
                  <SavingsOutlinedIcon />
                </Avatar>
              </Stack>
              <LinearProgress variant="determinate" value={freePct} sx={{ mt: 1.5, height: 6, borderRadius: 3 }} />
            </CardContent>
          </Card>
        </Grid>

        <Grid size={{ xs: 12, sm: 6, lg: 3 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Stack direction="row" justifyContent="space-between" alignItems="flex-start">
                <Box>
                  <Typography variant="caption" color="text.secondary" fontWeight={600}>
                    COSTO ESTIMADO ({usage.billing_month})
                  </Typography>
                  <Typography variant="h5" fontWeight={800} sx={{ mt: 0.5 }}>
                    ${Number(usage.estimated_total_usd || 0).toFixed(4)}
                  </Typography>
                  <Typography variant="caption" color="text.secondary">
                    USD estimados directo a Meta
                  </Typography>
                </Box>
                <Avatar sx={{ bgcolor: '#FFEDD5', color: '#EA580C' }}>
                  <AttachMoneyOutlinedIcon />
                </Avatar>
              </Stack>
            </CardContent>
          </Card>
        </Grid>

        <Grid size={{ xs: 12, sm: 6, lg: 3 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Stack direction="row" justifyContent="space-between" alignItems="flex-start">
                <Box>
                  <Typography variant="caption" color="text.secondary" fontWeight={600}>
                    ENVIADOS / ENTRANTES
                  </Typography>
                  <Typography variant="h5" fontWeight={800} sx={{ mt: 0.5 }}>
                    {usage.outbound_total_count} / {usage.inbound_free_count}
                  </Typography>
                  <Typography variant="caption" color="text.secondary">
                    Entrantes siempre $0.00
                  </Typography>
                </Box>
                <Avatar sx={{ bgcolor: '#CCFBF1', color: '#0D7A6F' }}>
                  <SendOutlinedIcon />
                </Avatar>
              </Stack>
            </CardContent>
          </Card>
        </Grid>

        <Grid size={{ xs: 12, sm: 6, lg: 3 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Stack direction="row" justifyContent="space-between" alignItems="flex-start">
                <Box>
                  <Typography variant="caption" color="text.secondary" fontWeight={600}>
                    CLOUDFLARE R2 MEDIA
                  </Typography>
                  <Typography variant="h5" fontWeight={800} sx={{ mt: 0.5 }}>
                    $0.00 Egress
                  </Typography>
                  <Typography variant="caption" color="text.secondary">
                    10 GB gratis/mes · máx {usage.storage_r2?.max_file_mb} MB/archivo
                  </Typography>
                </Box>
                <Avatar sx={{ bgcolor: '#E0E7FF', color: '#4338CA' }}>
                  <CloudQueueOutlinedIcon />
                </Avatar>
              </Stack>
            </CardContent>
          </Card>
        </Grid>
      </Grid>

      <Card>
        <CardContent sx={{ p: { xs: 2, sm: 3 } }}>
          <Typography variant="h6" gutterBottom>
            Desglose de Costos por Categoría Meta ({usage.region})
          </Typography>
          <TableContainer tabIndex={0} role="region" aria-label="Desglose de costos por categoría" sx={{ overflowX: 'auto' }}>
            <Table size="small">
              <TableHead>
                <TableRow>
                  <TableCell>Categoría</TableCell>
                  <TableCell align="right">Enviados</TableCell>
                  <TableCell align="right">Gratis</TableCell>
                  <TableCell align="right">Facturables</TableCell>
                  <TableCell align="right">Tarifa Unit. (USD)</TableCell>
                  <TableCell align="right">Subtotal (USD)</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {(usage.by_category || []).map((row: any) => (
                  <TableRow key={row.category} hover>
                    <TableCell>
                      <Chip
                        size="small"
                        label={row.category}
                        color={
                          row.category === 'MARKETING'
                            ? 'secondary'
                            : row.category === 'SERVICE'
                              ? 'success'
                              : 'primary'
                        }
                        variant="outlined"
                      />
                    </TableCell>
                    <TableCell align="right">{row.count}</TableCell>
                    <TableCell align="right">{row.free_count}</TableCell>
                    <TableCell align="right">{row.billable_count}</TableCell>
                    <TableCell align="right">${Number(row.unit_rate_usd).toFixed(4)}</TableCell>
                    <TableCell align="right">
                      <strong>${Number(row.estimated_cost_usd).toFixed(4)}</strong>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </TableContainer>
        </CardContent>
      </Card>
    </Stack>
  );
};
