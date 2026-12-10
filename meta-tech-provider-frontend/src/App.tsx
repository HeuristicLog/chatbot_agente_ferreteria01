import React, { useEffect, useState } from 'react';
import {
  AppBar,
  Box,
  Button,
  Chip,
  Container,
  Stack,
  Tab,
  Tabs,
  Toolbar,
  Typography,
} from '@mui/material';
import LogoutOutlinedIcon from '@mui/icons-material/LogoutOutlined';
import SettingsOutlinedIcon from '@mui/icons-material/SettingsOutlined';
import DevicesOutlinedIcon from '@mui/icons-material/DevicesOutlined';
import ArticleOutlinedIcon from '@mui/icons-material/ArticleOutlined';
import MonitorHeartOutlinedIcon from '@mui/icons-material/MonitorHeartOutlined';
import FactCheckOutlinedIcon from '@mui/icons-material/FactCheckOutlined';
import { apiRequest, getAuthToken, setAuthToken } from './api/client';
import { LoginView } from './components/LoginView';
import { CompanyConfigTab } from './components/CompanyConfigTab';
import { ChannelItem, ChannelsTab } from './components/ChannelsTab';
import { TemplatesTab } from './components/TemplatesTab';
import { MessagingMonitorTab } from './components/MessagingMonitorTab';
import { MetaRequirementsTab } from './components/MetaRequirementsTab';

export default function App() {
  const [user, setUser] = useState<any>(null);
  const [checking, setChecking] = useState(true);
  const [tab, setTab] = useState(0);
  const [channels, setChannels] = useState<ChannelItem[]>([]);

  useEffect(() => {
    const boot = async () => {
      if (!getAuthToken()) {
        setChecking(false);
        return;
      }
      const res = await apiRequest<any>('/auth/me');
      if (res.success && res.data) {
        setUser(res.data);
      } else {
        setAuthToken(null);
      }
      setChecking(false);
    };
    boot();
  }, []);

  useEffect(() => {
    if (!user) return;
    apiRequest<ChannelItem[]>('/meta/channels').then((res) => {
      if (res.success && Array.isArray(res.data)) {
        setChannels(res.data);
      }
    });
  }, [user]);

  const handleLogout = async () => {
    await apiRequest('/auth/logout', { method: 'POST' });
    setAuthToken(null);
    setUser(null);
  };

  if (checking) {
    return (
      <Box sx={{ minHeight: '100vh', display: 'grid', placeItems: 'center' }}>
        <Typography color="text.secondary">Verificando sesión segura...</Typography>
      </Box>
    );
  }

  if (!user) {
    return <LoginView onAuthenticated={(u) => setUser(u)} />;
  }

  return (
    <Box sx={{ minHeight: '100vh', bgcolor: 'background.default' }}>
      <AppBar position="sticky" color="inherit" elevation={0} sx={{ borderBottom: '1px solid #E2E8F0' }}>
        <Toolbar sx={{ gap: 2, flexWrap: 'wrap' }}>
          <Box sx={{ flexGrow: 1 }}>
            <Typography variant="subtitle1" fontWeight={800} color="primary.dark">
              Meta Tech Provider SaaS
            </Typography>
            <Typography variant="caption" color="text.secondary">
              {user.company?.name || 'Empresa'} · {user.email}
            </Typography>
          </Box>
          <Stack direction="row" spacing={1} alignItems="center">
            <Chip label="AES-256" color="success" size="small" variant="outlined" />
            <Chip label="Colas PostgreSQL" color="primary" size="small" variant="outlined" />
            <Button size="small" variant="outlined" startIcon={<LogoutOutlinedIcon />} onClick={handleLogout}>
              Salir
            </Button>
          </Stack>
        </Toolbar>

        <Container maxWidth="lg">
          <Tabs
            value={tab}
            onChange={(_, v) => setTab(v)}
            variant="scrollable"
            scrollButtons="auto"
            aria-label="Secciones de Meta Tech Provider"
          >
            <Tab icon={<SettingsOutlinedIcon fontSize="small" />} iconPosition="start" label="Configuración y SSL" />
            <Tab icon={<DevicesOutlinedIcon fontSize="small" />} iconPosition="start" label="Cloud API / Coexistencia" />
            <Tab icon={<ArticleOutlinedIcon fontSize="small" />} iconPosition="start" label="Plantillas WhatsApp" />
            <Tab icon={<MonitorHeartOutlinedIcon fontSize="small" />} iconPosition="start" label="Mensajes y Errores" />
            <Tab icon={<FactCheckOutlinedIcon fontSize="small" />} iconPosition="start" label="Requisitos Meta" />
          </Tabs>
        </Container>
      </AppBar>

      <Container maxWidth="lg" sx={{ py: 3.5 }}>
        {tab === 0 && <CompanyConfigTab />}
        {tab === 1 && <ChannelsTab onChannelsUpdated={setChannels} />}
        {tab === 2 && <TemplatesTab channels={channels} />}
        {tab === 3 && <MessagingMonitorTab channels={channels} />}
        {tab === 4 && <MetaRequirementsTab />}
      </Container>
    </Box>
  );
}
