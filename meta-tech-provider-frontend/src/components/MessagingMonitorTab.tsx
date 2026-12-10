import React, { useEffect, useState } from 'react';
import {
  Alert,
  AlertTitle,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  Grid,
  MenuItem,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  TextField,
  Typography,
} from '@mui/material';
import SendOutlinedIcon from '@mui/icons-material/SendOutlined';
import BugReportOutlinedIcon from '@mui/icons-material/BugReportOutlined';
import RefreshOutlinedIcon from '@mui/icons-material/RefreshOutlined';
import { apiRequest, ApiResponsePayload } from '../api/client';
import { ChannelItem } from './ChannelsTab';

export const MessagingMonitorTab: React.FC<{ channels: ChannelItem[] }> = ({ channels }) => {
  const [channelId, setChannelId] = useState<number | ''>('');
  const [to, setTo] = useState('593984407038');
  const [body, setBody] = useState('Hola desde la consola React + Laravel Meta Tech Provider (Video 1 App Review).');
  const [sendFeedback, setSendFeedback] = useState<ApiResponsePayload | null>(null);
  const [simFeedback, setSimFeedback] = useState<ApiResponsePayload | null>(null);
  const [monitor, setMonitor] = useState<any>(null);
  const [sending, setSending] = useState(false);

  useEffect(() => {
    if (channels.length > 0 && channelId === '') {
      setChannelId(channels[0].id);
    }
  }, [channels, channelId]);

  const loadMonitor = async () => {
    const res = await apiRequest<any>('/meta/monitor');
    if (res.success) {
      setMonitor(res.data);
    }
  };

  useEffect(() => {
    loadMonitor();
  }, []);

  const handleSendText = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!channelId) return;
    setSending(true);
    setSendFeedback(null);
    const res = await apiRequest('/meta/messages/text', {
      method: 'POST',
      body: JSON.stringify({ whatsapp_channel_id: channelId, to, body }),
    });
    setSending(false);
    setSendFeedback(res);
    loadMonitor();
  };

  const handleSimulate = async (errorKey: string) => {
    const res = await apiRequest('/meta/monitor/simulate-error', {
      method: 'POST',
      body: JSON.stringify({ error_key: errorKey }),
    });
    setSimFeedback(res);
    loadMonitor();
  };

  return (
    <Stack spacing={3}>
      <Grid container spacing={3}>
        <Grid size={{ xs: 12, md: 6 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Typography variant="h6" gutterBottom>
                Enviar Mensaje Real (Video 1 App Review)
              </Typography>
              <Box component="form" onSubmit={handleSendText} sx={{ mt: 2 }}>
                <Stack spacing={2}>
                  <TextField
                    select
                    label="Canal de Salida"
                    value={channelId}
                    onChange={(e) => setChannelId(Number(e.target.value))}
                    fullWidth
                  >
                    {channels.map((c) => (
                      <MenuItem key={c.id} value={c.id}>
                        {c.business_name} · {c.connection_type} ({c.mps_limit} mps)
                      </MenuItem>
                    ))}
                  </TextField>
                  <TextField
                    label="Teléfono destino (código país + número, sin +)"
                    value={to}
                    onChange={(e) => setTo(e.target.value)}
                    required
                    fullWidth
                  />
                  <TextField
                    label="Mensaje de texto"
                    value={body}
                    onChange={(e) => setBody(e.target.value)}
                    multiline
                    rows={3}
                    required
                    fullWidth
                  />
                  <Button
                    type="submit"
                    variant="contained"
                    startIcon={<SendOutlinedIcon />}
                    disabled={sending || !channelId}
                  >
                    {sending ? 'Enviando a Meta...' : 'Enviar Mensaje por WhatsApp Cloud API'}
                  </Button>
                </Stack>
              </Box>

              {sendFeedback && (
                <Alert severity={sendFeedback.success ? 'success' : 'error'} sx={{ mt: 2 }}>
                  <AlertTitle>
                    {sendFeedback.success
                      ? `Enviado (${sendFeedback.duration_ms ?? 0} ms)`
                      : `${sendFeedback.error_code} · Origen: ${sendFeedback.source} (${sendFeedback.duration_ms ?? 0} ms)`}
                  </AlertTitle>
                  {sendFeedback.message}
                  {sendFeedback.action_hint && (
                    <Typography variant="caption" display="block" sx={{ mt: 0.5, fontWeight: 600 }}>
                      Solución: {sendFeedback.action_hint}
                    </Typography>
                  )}
                </Alert>
              )}
            </CardContent>
          </Card>
        </Grid>

        <Grid size={{ xs: 12, md: 6 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Stack direction="row" spacing={1} alignItems="center" sx={{ mb: 1 }}>
                <BugReportOutlinedIcon color="secondary" />
                <Typography variant="h6">Simulador del Wrapper de Errores Meta / Red</Typography>
              </Stack>
              <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
                Prueba cómo el Wrapper intercepta y clasifica cada fallo sin escapar jamás errores crudos:
              </Typography>
              <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
                {[
                  { key: 'META_TIMEOUT', label: 'Timeout Meta (>15s)' },
                  { key: 'SSL_CERT_ERROR', label: 'Error SSL / Cert' },
                  { key: '190', label: '190 Token Expirado' },
                  { key: '131047', label: '131047 Ventana 24h' },
                  { key: '130429', label: '130429 Tope 20 mps' },
                  { key: '131042', label: '131042 Pago/Tarjeta' },
                  { key: '132000', label: '132000 Variables' },
                  { key: '200', label: '200 Falta App Review' },
                ].map((item) => (
                  <Button
                    key={item.key}
                    size="small"
                    variant="outlined"
                    color="secondary"
                    onClick={() => handleSimulate(item.key)}
                  >
                    {item.label}
                  </Button>
                ))}
              </Stack>

              {simFeedback && (
                <Alert severity="warning" sx={{ mt: 2 }}>
                  <AlertTitle>
                    [{simFeedback.source.toUpperCase()}] {simFeedback.error_code} (HTTP {simFeedback.http_code} ·{' '}
                    {simFeedback.duration_ms} ms)
                  </AlertTitle>
                  {simFeedback.message}
                  {simFeedback.action_hint && (
                    <Typography variant="caption" display="block" sx={{ mt: 0.5, fontWeight: 600 }}>
                      Acción: {simFeedback.action_hint}
                    </Typography>
                  )}
                </Alert>
              )}

              {monitor?.queue && (
                <Stack direction="row" spacing={1} sx={{ mt: 2.5 }} flexWrap="wrap" useFlexGap>
                  <Chip label={`Cola Laravel: ${monitor.queue.driver.toUpperCase()} (PostgreSQL)`} color="primary" />
                  <Chip label="Redis: DESACTIVADO" variant="outlined" />
                  <Chip label={`Jobs pendientes: ${monitor.queue.pending_jobs}`} size="small" />
                  <Chip
                    label={`Jobs fallidos: ${monitor.queue.failed_jobs}`}
                    color={monitor.queue.failed_jobs > 0 ? 'error' : 'success'}
                    size="small"
                  />
                </Stack>
              )}
            </CardContent>
          </Card>
        </Grid>
      </Grid>

      <Card>
        <CardContent>
          <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 2 }}>
            <Typography variant="h6">Auditoría de Llamadas y Errores (MetaApiWrapper)</Typography>
            <Button size="small" variant="outlined" startIcon={<RefreshOutlinedIcon />} onClick={loadMonitor}>
              Actualizar
            </Button>
          </Stack>
          <TableContainer tabIndex={0} role="region" aria-label="Tabla de auditoría de llamadas Meta" sx={{ maxHeight: 360, overflowX: 'auto' }}>
            <Table stickyHeader size="small" aria-label="Auditoría de llamadas Meta">
              <TableHead>
                <TableRow>
                  <TableCell>Acción</TableCell>
                  <TableCell>Estado</TableCell>
                  <TableCell>Origen / Código</TableCell>
                  <TableCell>Latencia</TableCell>
                  <TableCell>Mensaje detallado</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {(monitor?.api_logs || []).map((log: any) => (
                  <TableRow key={log.id} hover>
                    <TableCell>
                      <Typography variant="body2" fontWeight={600}>
                        {log.action}
                      </Typography>
                      <Typography variant="caption" color="text.secondary">
                        {log.endpoint}
                      </Typography>
                    </TableCell>
                    <TableCell>
                      <Chip
                        size="small"
                        color={log.success ? 'success' : 'error'}
                        label={log.success ? `OK ${log.http_status}` : `ERR ${log.http_status}`}
                      />
                    </TableCell>
                    <TableCell>
                      <Typography variant="caption" display="block">
                        {log.error_source || 'meta'}
                      </Typography>
                      <Typography variant="caption" color="text.secondary">
                        {log.error_code || '—'} {log.meta_raw_code ? `(#${log.meta_raw_code})` : ''}
                      </Typography>
                    </TableCell>
                    <TableCell>{log.duration_ms} ms</TableCell>
                    <TableCell sx={{ maxWidth: 380 }}>{log.message}</TableCell>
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
