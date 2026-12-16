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
import CloudQueueOutlinedIcon from '@mui/icons-material/CloudQueueOutlined';
import PhoneIphoneOutlinedIcon from '@mui/icons-material/PhoneIphoneOutlined';
import AddLinkOutlinedIcon from '@mui/icons-material/AddLinkOutlined';
import LaunchRoundedIcon from '@mui/icons-material/LaunchRounded';
import VerifiedOutlinedIcon from '@mui/icons-material/VerifiedOutlined';
import { apiRequest, ApiResponsePayload } from '../api/client';
import { EmbeddedSignupConfig, useMetaEmbeddedSignup } from '../hooks/useMetaEmbeddedSignup';

export interface ChannelItem {
  id: number;
  waba_id: string;
  phone_number_id: string;
  display_phone: string | null;
  business_name: string | null;
  connection_type: 'cloud_api' | 'coexistence';
  mps_limit: number;
  status: string;
  webhook_subscribed: boolean;
  phone_registered: boolean;
  token_masked: string | null;
}

interface ChannelsTabProps {
  onChannelsUpdated?: (channels: ChannelItem[]) => void;
}

export const ChannelsTab: React.FC<ChannelsTabProps> = ({ onChannelsUpdated }) => {
  const [channels, setChannels] = useState<ChannelItem[]>([]);
  const [metaCfg, setMetaCfg] = useState<EmbeddedSignupConfig | null>(null);
  const [selectedMode, setSelectedMode] = useState<'cloud_api' | 'coexistence'>('cloud_api');
  const [manual, setManual] = useState({
    business_name: '',
    waba_id: '',
    phone_number_id: '',
    display_phone: '',
    access_token: '',
    connection_type: 'cloud_api' as 'cloud_api' | 'coexistence',
  });
  const [feedback, setFeedback] = useState<ApiResponsePayload | null>(null);
  const [launchError, setLaunchError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const loadChannels = async () => {
    const res = await apiRequest<ChannelItem[]>('/meta/channels');
    if (res.success && Array.isArray(res.data)) {
      setChannels(res.data);
      onChannelsUpdated?.(res.data);
    }
  };

  useEffect(() => {
    loadChannels();
    apiRequest<any>('/meta/config').then((res) => {
      if (res.success && res.data?.meta_config) {
        const mc = res.data.meta_config;
        setMetaCfg({
          appId: mc.app_id || '',
          configId: mc.config_id || '',
          graphVersion: mc.graph_version || 'v21.0',
        });
      }
    });
  }, []);

  const { sdkReady, launching, sessionLogs, launchSignup } = useMetaEmbeddedSignup(metaCfg, (res) => {
    setFeedback(res);
    if (res.success) {
      loadChannels();
    }
  });

  const handleLaunchOfficialSignup = (mode: 'cloud_api' | 'coexistence') => {
    setSelectedMode(mode);
    setManual((m) => ({ ...m, connection_type: mode }));
    setLaunchError(null);
    const err = launchSignup(mode);
    if (err) {
      setLaunchError(err);
    }
  };

  const handleManualSave = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setFeedback(null);
    const res = await apiRequest('/meta/channels/manual', {
      method: 'POST',
      body: JSON.stringify(manual),
    });
    setSaving(false);
    setFeedback(res);
    if (res.success) {
      setManual({ ...manual, access_token: '' });
      loadChannels();
    }
  };

  return (
    <Stack spacing={3}>
      {/* Estado del SDK de Embedded Signup v4 + Session Logging */}
      <Alert severity="info" icon={<VerifiedOutlinedIcon />}>
        <AlertTitle>Embedded Signup v4 con Session Logging (Obligatorio para Coexistencia)</AlertTitle>
        Conecta números oficiales de tus clientes con 1 clic desde Octimel. El listener seguro{' '}
        <code>WA_EMBEDDED_SIGNUP</code> captura <code>waba_id</code> y <code>phone_number_id</code> validando
        estrictamente los orígenes oficiales de Meta.
        <Stack direction="row" spacing={1} sx={{ mt: 1 }} flexWrap="wrap" useFlexGap>
          <Chip
            size="small"
            color={sdkReady ? 'success' : 'warning'}
            label={sdkReady ? 'Facebook JS SDK: Listo' : 'Facebook JS SDK: Esperando App ID'}
          />
          <Chip size="small" variant="outlined" label="sessionInfoVersion: 3" />
          <Chip size="small" variant="outlined" label={`App ID: ${metaCfg?.appId || 'Sin configurar'}`} />
        </Stack>
      </Alert>

      {launchError && (
        <Alert severity="warning" onClose={() => setLaunchError(null)}>
          {launchError}
        </Alert>
      )}

      <Grid container spacing={2.5}>
        <Grid size={{ xs: 12, md: 6 }}>
          <Card
            sx={{
              borderColor: selectedMode === 'cloud_api' ? 'primary.main' : undefined,
              borderWidth: selectedMode === 'cloud_api' ? 2 : 1,
              height: '100%',
            }}
          >
            <CardContent>
              <Stack spacing={1.5}>
                <Stack direction="row" justifyContent="space-between" alignItems="center">
                  <Stack direction="row" spacing={1} alignItems="center">
                    <CloudQueueOutlinedIcon color="primary" />
                    <Typography variant="h6">Modalidad 1: Cloud API Puro</Typography>
                  </Stack>
                  <Chip label="80 - 1,000 mps" color="primary" size="small" />
                </Stack>
                <Typography variant="body2" color="text.secondary">
                  Número dedicado 100% a la nube. Ideal para alto volumen y automatización. Ejecuta{' '}
                  <code>POST /phone_number_id/register</code> tras el onboarding.
                </Typography>
                <Button
                  variant="contained"
                  startIcon={<LaunchRoundedIcon />}
                  disabled={launching}
                  onClick={() => handleLaunchOfficialSignup('cloud_api')}
                >
                  {launching && selectedMode === 'cloud_api'
                    ? 'Esperando popup de Meta...'
                    : 'Conectar con Meta (Cloud API)'}
                </Button>
              </Stack>
            </CardContent>
          </Card>
        </Grid>

        <Grid size={{ xs: 12, md: 6 }}>
          <Card
            sx={{
              borderColor: selectedMode === 'coexistence' ? 'secondary.main' : undefined,
              borderWidth: selectedMode === 'coexistence' ? 2 : 1,
              height: '100%',
            }}
          >
            <CardContent>
              <Stack spacing={1.5}>
                <Stack direction="row" justifyContent="space-between" alignItems="center">
                  <Stack direction="row" spacing={1} alignItems="center">
                    <PhoneIphoneOutlinedIcon color="secondary" />
                    <Typography variant="h6">Modalidad 2: Coexistencia</Typography>
                  </Stack>
                  <Chip label="Tope 20 mps · App + API" color="secondary" size="small" />
                </Stack>
                <Typography variant="body2" color="text.secondary">
                  El cliente conserva <strong>WhatsApp Business App en su celular</strong> y usa Octimel al mismo
                  tiempo. Envía <code>featureType: whatsapp_business_app_onboarding</code> + Session Logging y omite{' '}
                  <code>/register</code>.
                </Typography>
                <Button
                  color="secondary"
                  variant="contained"
                  startIcon={<LaunchRoundedIcon />}
                  disabled={launching}
                  onClick={() => handleLaunchOfficialSignup('coexistence')}
                >
                  {launching && selectedMode === 'coexistence'
                    ? 'Esperando popup de Meta...'
                    : 'Conectar con Meta (Coexistencia)'}
                </Button>
              </Stack>
            </CardContent>
          </Card>
        </Grid>
      </Grid>

      {/* Visor de Session Logging en vivo */}
      {sessionLogs.length > 0 && (
        <Card>
          <CardContent>
            <Typography variant="subtitle2" fontWeight={700} gutterBottom>
              Session Logging de Embedded Signup v4 (Eventos en vivo)
            </Typography>
            <Stack spacing={0.75}>
              {sessionLogs.map((log, i) => (
                <Typography key={i} variant="caption" sx={{ fontFamily: 'monospace' }}>
                  [{log.timestamp}] <strong>{log.event}</strong>
                  {log.waba_id ? ` · WABA=${log.waba_id}` : ''}
                  {log.phone_number_id ? ` · PN=${log.phone_number_id}` : ''}
                  {log.detail ? ` — ${log.detail}` : ''}
                </Typography>
              ))}
            </Stack>
          </CardContent>
        </Card>
      )}

      {feedback && (
        <Alert severity={feedback.success ? 'success' : 'error'}>
          <AlertTitle>{feedback.success ? 'Canal actualizado' : `Error (${feedback.error_code})`}</AlertTitle>
          {feedback.message}
        </Alert>
      )}

      <Card>
        <CardContent>
          <Typography variant="h6" gutterBottom>
            Registro / Actualización Manual de Canal (Token siempre cifrado AES-256)
          </Typography>
          <Box component="form" onSubmit={handleManualSave} sx={{ mt: 2 }}>
            <Grid container spacing={2}>
              <Grid size={{ xs: 12, sm: 4 }}>
                <TextField
                  label="Nombre Comercial del Canal"
                  value={manual.business_name}
                  onChange={(e) => setManual({ ...manual, business_name: e.target.value })}
                  required
                  fullWidth
                />
              </Grid>
              <Grid size={{ xs: 12, sm: 4 }}>
                <TextField
                  label="WABA ID"
                  value={manual.waba_id}
                  onChange={(e) => setManual({ ...manual, waba_id: e.target.value })}
                  required
                  fullWidth
                />
              </Grid>
              <Grid size={{ xs: 12, sm: 4 }}>
                <TextField
                  label="Phone Number ID"
                  value={manual.phone_number_id}
                  onChange={(e) => setManual({ ...manual, phone_number_id: e.target.value })}
                  required
                  fullWidth
                />
              </Grid>
              <Grid size={{ xs: 12, sm: 4 }}>
                <TextField
                  label="Teléfono visible (ej. +593...)"
                  value={manual.display_phone}
                  onChange={(e) => setManual({ ...manual, display_phone: e.target.value })}
                  fullWidth
                />
              </Grid>
              <Grid size={{ xs: 12, sm: 4 }}>
                <TextField
                  select
                  label="Modalidad de Conexión"
                  value={manual.connection_type}
                  onChange={(e) =>
                    setManual({ ...manual, connection_type: e.target.value as 'cloud_api' | 'coexistence' })
                  }
                  fullWidth
                >
                  <MenuItem value="cloud_api">Cloud API Puro (80+ mps)</MenuItem>
                  <MenuItem value="coexistence">Coexistencia (App + API, 20 mps)</MenuItem>
                </TextField>
              </Grid>
              <Grid size={{ xs: 12, sm: 4 }}>
                <TextField
                  label="Access Token de Meta (se cifra en BD)"
                  type="password"
                  value={manual.access_token}
                  onChange={(e) => setManual({ ...manual, access_token: e.target.value })}
                  fullWidth
                />
              </Grid>
            </Grid>
            <Box sx={{ mt: 2, display: 'flex', justifyContent: 'flex-end' }}>
              <Button type="submit" variant="outlined" startIcon={<AddLinkOutlinedIcon />} disabled={saving}>
                {saving ? 'Guardando...' : 'Guardar Canal Cifrado'}
              </Button>
            </Box>
          </Box>
        </CardContent>
      </Card>

      <Card>
        <CardContent>
          <Typography variant="h6" gutterBottom>
            Canales Conectados ({channels.length})
          </Typography>
          <TableContainer
            tabIndex={0}
            role="region"
            aria-label="Tabla de canales conectados"
            sx={{ maxHeight: 380, overflowX: 'auto' }}
          >
            <Table stickyHeader size="small">
              <TableHead>
                <TableRow>
                  <TableCell>Negocio</TableCell>
                  <TableCell>Phone Number ID / WABA</TableCell>
                  <TableCell>Modalidad</TableCell>
                  <TableCell>Límite MPS</TableCell>
                  <TableCell>Token Cifrado</TableCell>
                  <TableCell>Estado</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {channels.map((ch) => (
                  <TableRow key={ch.id} hover>
                    <TableCell>
                      <Typography variant="body2" fontWeight={600}>
                        {ch.business_name}
                      </Typography>
                      <Typography variant="caption" color="text.secondary">
                        {ch.display_phone || 'Sin número visible'}
                      </Typography>
                    </TableCell>
                    <TableCell>
                      <Typography variant="caption" display="block">
                        PN: {ch.phone_number_id}
                      </Typography>
                      <Typography variant="caption" color="text.secondary">
                        WABA: {ch.waba_id}
                      </Typography>
                    </TableCell>
                    <TableCell>
                      <Chip
                        size="small"
                        color={ch.connection_type === 'coexistence' ? 'secondary' : 'primary'}
                        label={ch.connection_type === 'coexistence' ? 'Coexistencia' : 'Cloud API'}
                      />
                    </TableCell>
                    <TableCell>{ch.mps_limit} mps</TableCell>
                    <TableCell>
                      <code>{ch.token_masked || 'Cifrado'}</code>
                    </TableCell>
                    <TableCell>
                      <Chip size="small" color="success" variant="outlined" label={ch.status} />
                    </TableCell>
                  </TableRow>
                ))}
                {channels.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={6} align="center">
                      No hay canales registrados todavía.
                    </TableCell>
                  </TableRow>
                )}
              </TableBody>
            </Table>
          </TableContainer>
        </CardContent>
      </Card>
    </Stack>
  );
};
