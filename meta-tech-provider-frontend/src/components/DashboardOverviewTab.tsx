import React, { useEffect, useState } from 'react';
import {
  Avatar,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  Divider,
  Grid,
  LinearProgress,
  Stack,
  Step,
  StepLabel,
  Stepper,
  Typography,
} from '@mui/material';
import DevicesOutlinedIcon from '@mui/icons-material/DevicesOutlined';
import SpeedOutlinedIcon from '@mui/icons-material/SpeedOutlined';
import HttpsOutlinedIcon from '@mui/icons-material/HttpsOutlined';
import StorageOutlinedIcon from '@mui/icons-material/StorageOutlined';
import ArrowForwardRoundedIcon from '@mui/icons-material/ArrowForwardRounded';
import VerifiedUserOutlinedIcon from '@mui/icons-material/VerifiedUserOutlined';
import ArticleOutlinedIcon from '@mui/icons-material/ArticleOutlined';
import SendOutlinedIcon from '@mui/icons-material/SendOutlined';
import { apiRequest } from '../api/client';
import { ChannelItem } from './ChannelsTab';

interface DashboardOverviewProps {
  user: any;
  channels: ChannelItem[];
  onNavigate: (section: string) => void;
}

export const DashboardOverviewTab: React.FC<DashboardOverviewProps> = ({ user, channels, onNavigate }) => {
  const [monitor, setMonitor] = useState<any>(null);
  const [configData, setConfigData] = useState<any>(null);

  useEffect(() => {
    apiRequest<any>('/meta/monitor').then((r) => r.success && setMonitor(r.data));
    apiRequest<any>('/meta/config').then((r) => r.success && setConfigData(r.data));
  }, []);

  const sslValid = configData?.company?.ssl_status === 'valid';
  const hasSecrets = Boolean(configData?.meta_config?.has_app_secret && configData?.meta_config?.app_id);
  const hasChannels = channels.length > 0;
  const maxMps = channels.reduce((acc, c) => Math.max(acc, c.mps_limit || 80), 0) || 80;
  const completedSteps = [sslValid, hasSecrets, hasChannels, Boolean(configData?.company?.business_verified)].filter(
    Boolean
  ).length;
  const readinessPct = Math.round((completedSteps / 4) * 100);

  const kpis = [
    {
      label: 'Canales WhatsApp',
      value: String(channels.length),
      sub: channels.some((c) => c.connection_type === 'coexistence')
        ? 'Cloud API + Coexistencia'
        : 'Cloud API listo',
      icon: <DevicesOutlinedIcon />,
      bg: '#CCFBF1',
      fg: '#0D7A6F',
    },
    {
      label: 'Capacidad Máxima',
      value: `${maxMps} mps`,
      sub: 'Coexistencia: tope 20 mps',
      icon: <SpeedOutlinedIcon />,
      bg: '#FFEDD5',
      fg: '#EA580C',
    },
    {
      label: 'Certificado SSL/TLS',
      value: sslValid ? 'VÁLIDO' : 'PENDIENTE',
      sub: configData?.company?.domain || 'Configura dominio HTTPS',
      icon: <HttpsOutlinedIcon />,
      bg: sslValid ? '#DCFCE7' : '#FEF3C7',
      fg: sslValid ? '#15803D' : '#B45309',
    },
    {
      label: 'Colas PostgreSQL',
      value: `${monitor?.queue?.pending_jobs ?? 0} en cola`,
      sub: 'Driver nativo · Sin Redis',
      icon: <StorageOutlinedIcon />,
      bg: '#E0E7FF',
      fg: '#4338CA',
    },
  ];

  return (
    <Stack spacing={3}>
      {/* Hero Banner */}
      <Card
        sx={{
          background: 'linear-gradient(135deg, #0F172A 0%, #115E59 60%, #0D7A6F 100%)',
          color: '#FFFFFF',
          border: 'none',
        }}
      >
        <CardContent sx={{ p: { xs: 2.5, sm: 3.5 } }}>
          <Grid container spacing={2.5} alignItems="center">
            <Grid size={{ xs: 12, md: 8 }}>
              <Chip
                icon={<VerifiedUserOutlinedIcon sx={{ color: '#5EEAD4 !important' }} />}
                label="Arquitectura OWASP · Cifrado AES-256-CBC · Zero Redis"
                size="small"
                sx={{ bgcolor: 'rgba(255,255,255,0.12)', color: '#E2E8F0', mb: 1.5 }}
              />
              <Typography variant="h5" fontWeight={800} gutterBottom>
                Bienvenido, {user?.name || 'Administrador'}
              </Typography>
              <Typography variant="body2" sx={{ color: 'rgba(255,255,255,0.82)', maxWidth: 620 }}>
                Administra credenciales cifradas de <strong>{user?.company?.name}</strong>, conecta clientes por{' '}
                <strong>Cloud API</strong> o <strong>Coexistencia</strong>, publica plantillas en vivo y monitorea
                errores de Meta en tiempo real.
              </Typography>
            </Grid>
            <Grid size={{ xs: 12, md: 4 }}>
              <Stack direction={{ xs: 'row', md: 'column' }} spacing={1.25} flexWrap="wrap">
                <Button
                  variant="contained"
                  color="secondary"
                  endIcon={<ArrowForwardRoundedIcon />}
                  onClick={() => onNavigate('templates')}
                  fullWidth
                >
                  Crear / Publicar Plantilla
                </Button>
                <Button
                  variant="outlined"
                  sx={{
                    color: '#FFFFFF',
                    borderColor: 'rgba(255,255,255,0.35)',
                    '&:hover': { borderColor: '#FFFFFF', bgcolor: 'rgba(255,255,255,0.08)' },
                  }}
                  endIcon={<SendOutlinedIcon />}
                  onClick={() => onNavigate('messaging')}
                  fullWidth
                >
                  Enviar Mensaje / Ver Errores
                </Button>
              </Stack>
            </Grid>
          </Grid>
        </CardContent>
      </Card>

      {/* 4 KPI Cards */}
      <Grid container spacing={2.5}>
        {kpis.map((kpi) => (
          <Grid key={kpi.label} size={{ xs: 12, sm: 6, lg: 3 }}>
            <Card sx={{ height: '100%' }}>
              <CardContent>
                <Stack direction="row" justifyContent="space-between" alignItems="flex-start" spacing={1.5}>
                  <Box sx={{ minWidth: 0 }}>
                    <Typography variant="caption" color="text.secondary" fontWeight={600}>
                      {kpi.label}
                    </Typography>
                    <Typography variant="h5" fontWeight={800} sx={{ mt: 0.5 }}>
                      {kpi.value}
                    </Typography>
                    <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 0.5 }}>
                      {kpi.sub}
                    </Typography>
                  </Box>
                  <Avatar sx={{ bgcolor: kpi.bg, color: kpi.fg, width: 44, height: 44 }}>{kpi.icon}</Avatar>
                </Stack>
              </CardContent>
            </Card>
          </Grid>
        ))}
      </Grid>

      {/* App Review Readiness Stepper */}
      <Card>
        <CardContent sx={{ p: { xs: 2.5, sm: 3 } }}>
          <Stack
            direction={{ xs: 'column', sm: 'row' }}
            justifyContent="space-between"
            alignItems={{ sm: 'center' }}
            spacing={1}
            sx={{ mb: 2 }}
          >
            <Box>
              <Typography variant="h6">Progreso para Aprobación Meta Tech Provider</Typography>
              <Typography variant="body2" color="text.secondary">
                Completa los 4 hitos antes de enviar tus 2 videos al App Review de Meta.
              </Typography>
            </Box>
            <Chip label={`${readinessPct}% listo`} color={readinessPct === 100 ? 'success' : 'primary'} />
          </Stack>

          <LinearProgress
            variant="determinate"
            value={readinessPct}
            sx={{ height: 8, borderRadius: 4, mb: 3, bgcolor: '#E2E8F0' }}
          />

          <Stepper activeStep={completedSteps} alternativeLabel sx={{ overflowX: 'auto', pb: 1 }}>
            <Step completed={sslValid}>
              <StepLabel>Dominio HTTPS + SSL</StepLabel>
            </Step>
            <Step completed={hasSecrets}>
              <StepLabel>Credenciales Cifradas</StepLabel>
            </Step>
            <Step completed={hasChannels}>
              <StepLabel>Canal Conectado</StepLabel>
            </Step>
            <Step completed={Boolean(configData?.company?.business_verified)}>
              <StepLabel>Videos 1 &amp; 2 App Review</StepLabel>
            </Step>
          </Stepper>

          <Divider sx={{ my: 2.5 }} />

          <Grid container spacing={2}>
            <Grid size={{ xs: 12, sm: 4 }}>
              <Button
                fullWidth
                variant="outlined"
                startIcon={<HttpsOutlinedIcon />}
                onClick={() => onNavigate('config')}
              >
                Configurar Empresa y SSL
              </Button>
            </Grid>
            <Grid size={{ xs: 12, sm: 4 }}>
              <Button
                fullWidth
                variant="outlined"
                startIcon={<DevicesOutlinedIcon />}
                onClick={() => onNavigate('channels')}
              >
                Conectar Cloud API / Coexistencia
              </Button>
            </Grid>
            <Grid size={{ xs: 12, sm: 4 }}>
              <Button
                fullWidth
                variant="outlined"
                startIcon={<ArticleOutlinedIcon />}
                onClick={() => onNavigate('requirements')}
              >
                Ver Checklist Oficial Meta
              </Button>
            </Grid>
          </Grid>
        </CardContent>
      </Card>
    </Stack>
  );
};
