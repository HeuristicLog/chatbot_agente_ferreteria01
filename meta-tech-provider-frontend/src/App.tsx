import React, { useEffect, useState } from 'react';
import {
  AppBar,
  Avatar,
  Badge,
  Box,
  Button,
  Chip,
  Container,
  Divider,
  Drawer,
  IconButton,
  List,
  ListItem,
  ListItemButton,
  ListItemIcon,
  ListItemText,
  Stack,
  Toolbar,
  Tooltip,
  Typography,
  useMediaQuery,
  useTheme,
} from '@mui/material';
import MenuRoundedIcon from '@mui/icons-material/MenuRounded';
import DashboardOutlinedIcon from '@mui/icons-material/DashboardOutlined';
import SettingsOutlinedIcon from '@mui/icons-material/SettingsOutlined';
import DevicesOutlinedIcon from '@mui/icons-material/DevicesOutlined';
import ArticleOutlinedIcon from '@mui/icons-material/ArticleOutlined';
import MonitorHeartOutlinedIcon from '@mui/icons-material/MonitorHeartOutlined';
import FactCheckOutlinedIcon from '@mui/icons-material/FactCheckOutlined';
import ForumOutlinedIcon from '@mui/icons-material/ForumOutlined';
import RequestQuoteOutlinedIcon from '@mui/icons-material/RequestQuoteOutlined';
import InsightsOutlinedIcon from '@mui/icons-material/InsightsOutlined';
import LogoutOutlinedIcon from '@mui/icons-material/LogoutOutlined';
import VerifiedUserOutlinedIcon from '@mui/icons-material/VerifiedUserOutlined';
import { apiRequest, getAuthToken, setAuthToken } from './api/client';
import { LoginView } from './components/LoginView';
import { DashboardOverviewTab } from './components/DashboardOverviewTab';
import { CompanyConfigTab } from './components/CompanyConfigTab';
import { ChannelItem, ChannelsTab } from './components/ChannelsTab';
import { TemplatesTab } from './components/TemplatesTab';
import { InboxTab } from './components/InboxTab';
import { UsageBillingTab } from './components/UsageBillingTab';
import { AnalyticsSlaTab } from './components/AnalyticsSlaTab';
import { MessagingMonitorTab } from './components/MessagingMonitorTab';
import { MetaRequirementsTab } from './components/MetaRequirementsTab';

const DRAWER_WIDTH = 276;

type SectionKey =
  | 'dashboard'
  | 'inbox'
  | 'sla'
  | 'templates'
  | 'usage'
  | 'config'
  | 'channels'
  | 'messaging'
  | 'requirements';

const NAV_ITEMS: { key: SectionKey; label: string; subtitle: string; icon: React.ReactNode }[] = [
  { key: 'dashboard', label: 'Resumen Ejecutivo', subtitle: 'KPIs y estado general', icon: <DashboardOutlinedIcon /> },
  { key: 'inbox', label: 'Bandeja Chatwoot', subtitle: 'Favoritos, LexoRank y Notas', icon: <ForumOutlinedIcon /> },
  { key: 'sla', label: 'SLA, Etiquetas y Auditoría', subtitle: 'Métricas al segundo y Tags', icon: <InsightsOutlinedIcon /> },
  { key: 'templates', label: 'Plantillas (CRUD)', subtitle: 'Crear, editar, borrar y publicar', icon: <ArticleOutlinedIcon /> },
  { key: 'usage', label: 'Consumo y Costos', subtitle: 'Cuota gratis, USD y tarjeta', icon: <RequestQuoteOutlinedIcon /> },
  { key: 'channels', label: 'Cloud API / Coexistencia', subtitle: 'Canales y límite MPS', icon: <DevicesOutlinedIcon /> },
  { key: 'config', label: 'Configuración y SSL', subtitle: 'Empresa, dominio y llaves', icon: <SettingsOutlinedIcon /> },
  { key: 'messaging', label: 'Monitor y Errores', subtitle: 'Wrapper Meta y colas PG', icon: <MonitorHeartOutlinedIcon /> },
  { key: 'requirements', label: 'Guía App Review', subtitle: 'Dominios, SSL y Videos 1-2', icon: <FactCheckOutlinedIcon /> },
];

export default function App() {
  const muiTheme = useTheme();
  const isDesktop = useMediaQuery(muiTheme.breakpoints.up('md'));

  const [user, setUser] = useState<any>(null);
  const [checking, setChecking] = useState(true);
  const [section, setSection] = useState<SectionKey>('dashboard');
  const [mobileOpen, setMobileOpen] = useState(false);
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
      <Box sx={{ minHeight: '100dvh', display: 'grid', placeItems: 'center', bgcolor: 'background.default' }}>
        <Typography color="text.secondary" fontWeight={600}>
          Verificando sesión cifrada...
        </Typography>
      </Box>
    );
  }

  if (!user) {
    return <LoginView onAuthenticated={(u) => setUser(u)} />;
  }

  const activeNav = NAV_ITEMS.find((n) => n.key === section) || NAV_ITEMS[0];

  const drawerContent = (
    <Box sx={{ height: '100%', display: 'flex', flexDirection: 'column', bgcolor: '#FFFFFF' }}>
      {/* Brand Header */}
      <Box sx={{ p: 2.5, pb: 2 }}>
        <Stack direction="row" spacing={1.5} alignItems="center">
          <Avatar
            variant="rounded"
            sx={{
              width: 40,
              height: 40,
              borderRadius: 2.5,
              background: 'linear-gradient(135deg, #0D7A6F 0%, #095A52 100%)',
              fontWeight: 800,
              fontSize: 16,
            }}
          >
            MT
          </Avatar>
          <Box sx={{ minWidth: 0 }}>
            <Typography variant="subtitle1" fontWeight={800} lineHeight={1.2} noWrap>
              Meta Tech Provider
            </Typography>
            <Typography variant="caption" color="text.secondary" noWrap display="block">
              WhatsApp SaaS Console
            </Typography>
          </Box>
        </Stack>

        {/* Active Company Pill */}
        <Box
          sx={{
            mt: 2,
            p: 1.5,
            borderRadius: 2.5,
            bgcolor: '#F8FAFC',
            border: '1px solid rgba(15, 23, 42, 0.08)',
          }}
        >
          <Typography variant="caption" color="text.secondary" fontWeight={600} display="block">
            EMPRESA ACTIVA
          </Typography>
          <Typography variant="body2" fontWeight={700} noWrap>
            {user.company?.name || 'Mi Empresa'}
          </Typography>
          <Stack direction="row" spacing={0.75} sx={{ mt: 1 }} flexWrap="wrap" useFlexGap>
            <Chip
              size="small"
              icon={<VerifiedUserOutlinedIcon sx={{ fontSize: 14 }} />}
              label="AES-256"
              color="success"
              variant="outlined"
              sx={{ height: 22, fontSize: 11 }}
            />
            <Chip
              size="small"
              label="Colas PG"
              color="primary"
              variant="outlined"
              sx={{ height: 22, fontSize: 11 }}
            />
          </Stack>
        </Box>
      </Box>

      <Divider />

      {/* Navigation Landmark */}
      <Box component="nav" aria-label="Navegación principal" sx={{ flex: 1, overflowY: 'auto', px: 1.5, py: 1.5 }}>
        <List disablePadding>
          {NAV_ITEMS.map((item) => {
            const isCurrent = section === item.key;
            return (
              <ListItem key={item.key} disablePadding>
                <ListItemButton
                  aria-current={isCurrent ? 'page' : undefined}
                  onClick={() => {
                    setSection(item.key);
                    setMobileOpen(false);
                  }}
                  sx={{ py: 1.1, px: 1.5 }}
                >
                  <ListItemIcon sx={{ minWidth: 38 }}>
                    {item.key === 'channels' ? (
                      <Badge badgeContent={channels.length} color="primary" max={9}>
                        {item.icon}
                      </Badge>
                    ) : (
                      item.icon
                    )}
                  </ListItemIcon>
                  <ListItemText
                    primary={item.label}
                    secondary={item.subtitle}
                    primaryTypographyProps={{ fontSize: 13.5, fontWeight: isCurrent ? 700 : 600 }}
                    secondaryTypographyProps={{ fontSize: 11, noWrap: true }}
                  />
                </ListItemButton>
              </ListItem>
            );
          })}
        </List>
      </Box>

      <Divider />

      {/* User Footer */}
      <Box sx={{ p: 2 }}>
        <Stack direction="row" spacing={1.25} alignItems="center" sx={{ mb: 1.5 }}>
          <Avatar sx={{ width: 34, height: 34, bgcolor: '#EA580C', fontSize: 14, fontWeight: 700 }}>
            {(user.name || 'A').charAt(0).toUpperCase()}
          </Avatar>
          <Box sx={{ minWidth: 0, flex: 1 }}>
            <Typography variant="body2" fontWeight={700} noWrap>
              {user.name}
            </Typography>
            <Typography variant="caption" color="text.secondary" noWrap display="block">
              {user.email}
            </Typography>
          </Box>
        </Stack>
        <Button
          fullWidth
          size="small"
          variant="outlined"
          color="inherit"
          startIcon={<LogoutOutlinedIcon />}
          onClick={handleLogout}
          sx={{ borderColor: 'rgba(15, 23, 42, 0.16)', color: 'text.secondary' }}
        >
          Cerrar Sesión
        </Button>
      </Box>
    </Box>
  );

  return (
    <Box sx={{ display: 'flex', minHeight: '100dvh', bgcolor: 'background.default' }}>
      {/* Sidebar Drawer */}
      <Box component="aside" sx={{ width: { md: DRAWER_WIDTH }, flexShrink: { md: 0 } }}>
        {isDesktop ? (
          <Drawer
            variant="permanent"
            open
            PaperProps={{
              sx: {
                width: DRAWER_WIDTH,
                borderRight: '1px solid rgba(15, 23, 42, 0.08)',
              },
            }}
          >
            {drawerContent}
          </Drawer>
        ) : (
          <Drawer
            variant="temporary"
            open={mobileOpen}
            onClose={() => setMobileOpen(false)}
            ModalProps={{ keepMounted: true }}
            PaperProps={{ sx: { width: Math.min(DRAWER_WIDTH, 300) } }}
          >
            {drawerContent}
          </Drawer>
        )}
      </Box>

      {/* Main Content Area */}
      <Box sx={{ flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column' }}>
        <AppBar
          position="sticky"
          color="inherit"
          elevation={0}
          sx={{
            bgcolor: 'rgba(255, 255, 255, 0.85)',
            backdropFilter: 'blur(12px)',
            borderBottom: '1px solid rgba(15, 23, 42, 0.08)',
            pt: 'env(safe-area-inset-top, 0px)',
          }}
        >
          <Toolbar sx={{ gap: 1.5, minHeight: { xs: 60, sm: 68 } }}>
            {!isDesktop && (
              <IconButton
                edge="start"
                aria-label="Abrir menú de navegación"
                onClick={() => setMobileOpen(true)}
                sx={{ color: 'text.primary' }}
              >
                <MenuRoundedIcon />
              </IconButton>
            )}
            <Box sx={{ flexGrow: 1, minWidth: 0 }}>
              <Typography variant="h6" fontSize={{ xs: 16, sm: 18 }} lineHeight={1.2} noWrap>
                {activeNav.label}
              </Typography>
              <Typography variant="caption" color="text.secondary" noWrap display="block">
                {activeNav.subtitle}
              </Typography>
            </Box>
            <Stack direction="row" spacing={1} alignItems="center">
              <Tooltip title="Todas las llaves y tokens cifrados con AES-256-CBC + HMAC">
                <Chip
                  label="OWASP Hardened"
                  color="success"
                  size="small"
                  sx={{ display: { xs: 'none', sm: 'inline-flex' } }}
                />
              </Tooltip>
              <Chip
                label={`${channels.length} canal${channels.length === 1 ? '' : 'es'}`}
                color="primary"
                variant="outlined"
                size="small"
              />
            </Stack>
          </Toolbar>
        </AppBar>

        <Box component="main" sx={{ flex: 1, py: { xs: 2.5, sm: 3.5 } }}>
          <Container maxWidth="lg" sx={{ px: { xs: 1.5, sm: 3 } }}>
            {section === 'dashboard' && (
              <DashboardOverviewTab
                user={user}
                channels={channels}
                onNavigate={(k) => setSection(k as SectionKey)}
              />
            )}
            {section === 'inbox' && <InboxTab channels={channels} />}
            {section === 'sla' && <AnalyticsSlaTab />}
            {section === 'usage' && <UsageBillingTab />}
            {section === 'config' && <CompanyConfigTab />}
            {section === 'channels' && <ChannelsTab onChannelsUpdated={setChannels} />}
            {section === 'templates' && <TemplatesTab channels={channels} />}
            {section === 'messaging' && <MessagingMonitorTab channels={channels} />}
            {section === 'requirements' && <MetaRequirementsTab />}
          </Container>
        </Box>
      </Box>
    </Box>
  );
}
