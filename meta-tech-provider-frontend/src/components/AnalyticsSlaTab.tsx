import React, { useEffect, useState } from 'react';
import {
  Alert,
  Avatar,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  Grid,
  IconButton,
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
import TimerOutlinedIcon from '@mui/icons-material/TimerOutlined';
import VerifiedOutlinedIcon from '@mui/icons-material/VerifiedOutlined';
import WarningAmberOutlinedIcon from '@mui/icons-material/WarningAmberOutlined';
import LocalOfferOutlinedIcon from '@mui/icons-material/LocalOfferOutlined';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import ArrowUpwardRoundedIcon from '@mui/icons-material/ArrowUpwardRounded';
import SecurityOutlinedIcon from '@mui/icons-material/SecurityOutlined';
import { apiRequest } from '../api/client';

function fmtSec(sec?: number | null): string {
  if (!sec) return '0s';
  const m = Math.floor(sec / 60);
  const s = sec % 60;
  return m > 0 ? `${m}m ${s}s` : `${s}s`;
}

export const AnalyticsSlaTab: React.FC = () => {
  const [data, setData] = useState<any>(null);
  const [tags, setTags] = useState<any[]>([]);
  const [tagName, setTagName] = useState('');
  const [tagScope, setTagScope] = useState<'global' | 'personal'>('global');
  const [tagColor, setTagColor] = useState('#0D7A6F');
  const [msg, setMsg] = useState<string | null>(null);

  const loadAll = async () => {
    const [slaRes, tagRes] = await Promise.all([
      apiRequest<any>('/meta/analytics/sla'),
      apiRequest<any>('/meta/tags'),
    ]);
    if (slaRes.success) setData(slaRes.data);
    if (tagRes.success) setTags(tagRes.data?.all || []);
  };

  useEffect(() => {
    loadAll();
  }, []);

  const handleCreateTag = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!tagName.trim()) return;
    const res = await apiRequest('/meta/tags', {
      method: 'POST',
      body: JSON.stringify({ name: tagName, scope: tagScope, color: tagColor }),
    });
    setMsg(res.message);
    if (res.success) {
      setTagName('');
      loadAll();
    }
  };

  const handleDeleteTag = async (id: number) => {
    await apiRequest(`/meta/tags/${id}`, { method: 'DELETE' });
    loadAll();
  };

  const handleMoveTagUp = async (tag: any) => {
    const first = tags.find((t) => t.id !== tag.id);
    await apiRequest('/meta/order/move', {
      method: 'POST',
      body: JSON.stringify({
        orderable_type: 'tag',
        orderable_id: tag.id,
        prev_rank: null,
        next_rank: first?.lexo_rank || '0|hzzzzz:',
        group_key: 'tags',
        scope: 'company',
      }),
    });
    loadAll();
  };

  const kpis = data?.kpis || {};

  return (
    <Stack spacing={3}>
      {/* 4 KPIs SLA */}
      <Grid container spacing={2.5}>
        {[
          {
            label: '1RA RESPUESTA PROM.',
            value: fmtSec(kpis.avg_first_response_seconds),
            sub: 'Precisión al segundo',
            icon: <TimerOutlinedIcon />,
            bg: '#CCFBF1',
            fg: '#0D7A6F',
          },
          {
            label: 'CUMPLIMIENTO SLA',
            value: `${kpis.sla_compliance_pct ?? 100}%`,
            sub: `${kpis.total_events_measured ?? 0} eventos medidos`,
            icon: <VerifiedOutlinedIcon />,
            bg: '#DCFCE7',
            fg: '#15803D',
          },
          {
            label: 'INCUMPLIMIENTOS SLA',
            value: String(kpis.breached_events ?? 0),
            sub: `${kpis.breached_conversations ?? 0} chats en alerta`,
            icon: <WarningAmberOutlinedIcon />,
            bg: '#FEE2E2',
            fg: '#DC2626',
          },
          {
            label: 'ETIQUETAS ACTIVAS',
            value: String(tags.length),
            sub: 'Globales + Personales (LexoRank)',
            icon: <LocalOfferOutlinedIcon />,
            bg: '#FFEDD5',
            fg: '#EA580C',
          },
        ].map((k) => (
          <Grid key={k.label} size={{ xs: 12, sm: 6, lg: 3 }}>
            <Card sx={{ height: '100%' }}>
              <CardContent>
                <Stack direction="row" justifyContent="space-between" alignItems="flex-start">
                  <Box>
                    <Typography variant="caption" color="text.secondary" fontWeight={700}>
                      {k.label}
                    </Typography>
                    <Typography variant="h5" fontWeight={800} sx={{ mt: 0.5 }}>
                      {k.value}
                    </Typography>
                    <Typography variant="caption" color="text.secondary">
                      {k.sub}
                    </Typography>
                  </Box>
                  <Avatar sx={{ bgcolor: k.bg, color: k.fg }}>{k.icon}</Avatar>
                </Stack>
              </CardContent>
            </Card>
          </Grid>
        ))}
      </Grid>

      {/* Gestor de Etiquetas Globales + Personales + LexoRank */}
      <Card>
        <CardContent sx={{ p: { xs: 2, sm: 3 } }}>
          <Typography variant="h6" gutterBottom>
            Etiquetas Globales y Personales (Tabla Polimórfica + Orden LexoRank)
          </Typography>
          {msg && (
            <Alert severity="info" sx={{ mb: 2 }} onClose={() => setMsg(null)}>
              {msg}
            </Alert>
          )}
          <Box component="form" onSubmit={handleCreateTag} sx={{ mb: 2.5 }}>
            <Grid container spacing={1.5} alignItems="center">
              <Grid size={{ xs: 12, sm: 4 }}>
                <TextField label="Nombre de etiqueta" value={tagName} onChange={(e) => setTagName(e.target.value)} required fullWidth />
              </Grid>
              <Grid size={{ xs: 6, sm: 3 }}>
                <TextField select label="Ámbito" value={tagScope} onChange={(e) => setTagScope(e.target.value as 'global' | 'personal')} fullWidth>
                  <MenuItem value="global">🌐 Global (Empresa)</MenuItem>
                  <MenuItem value="personal">🔒 Personal (Solo tú)</MenuItem>
                </TextField>
              </Grid>
              <Grid size={{ xs: 6, sm: 2 }}>
                <TextField type="color" label="Color" value={tagColor} onChange={(e) => setTagColor(e.target.value)} fullWidth />
              </Grid>
              <Grid size={{ xs: 12, sm: 3 }}>
                <Button type="submit" variant="contained" fullWidth>
                  Crear Etiqueta
                </Button>
              </Grid>
            </Grid>
          </Box>

          <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
            {tags.map((t) => (
              <Box
                key={t.id}
                sx={{
                  display: 'inline-flex',
                  alignItems: 'center',
                  gap: 0.5,
                  px: 1.25,
                  py: 0.5,
                  borderRadius: 2,
                  border: `1px solid ${t.color}`,
                  bgcolor: '#FFFFFF',
                }}
              >
                <Chip size="small" label={`${t.scope === 'personal' ? '🔒 ' : '🌐 '}${t.name}`} sx={{ bgcolor: t.color, color: '#fff', height: 22 }} />
                <Typography variant="caption" color="text.secondary" sx={{ fontFamily: 'monospace', fontSize: 10 }}>
                  {t.lexo_rank}
                </Typography>
                <IconButton size="small" aria-label="Subir LexoRank" onClick={() => handleMoveTagUp(t)}>
                  <ArrowUpwardRoundedIcon fontSize="small" />
                </IconButton>
                <IconButton size="small" color="error" aria-label="Eliminar etiqueta" onClick={() => handleDeleteTag(t.id)}>
                  <DeleteOutlineIcon fontSize="small" />
                </IconButton>
              </Box>
            ))}
          </Stack>
        </CardContent>
      </Card>

      {/* Ranking de Agentes SLA + Auditoría Forense */}
      <Grid container spacing={2.5}>
        <Grid size={{ xs: 12, md: 6 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Typography variant="h6" gutterBottom>
                Rendimiento SLA por Agente
              </Typography>
              <TableContainer tabIndex={0} role="region" aria-label="Rendimiento SLA por agente" sx={{ overflowX: 'auto' }}>
                <Table size="small">
                  <TableHead>
                    <TableRow>
                      <TableCell>Agente</TableCell>
                      <TableCell align="right">Respuestas</TableCell>
                      <TableCell align="right">Prom. (s)</TableCell>
                      <TableCell align="right">Cumplimiento</TableCell>
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {(data?.by_agent || []).map((a: any, idx: number) => (
                      <TableRow key={idx} hover>
                        <TableCell>{a.agent_name}</TableCell>
                        <TableCell align="right">{a.responses_count}</TableCell>
                        <TableCell align="right">{fmtSec(a.avg_response_seconds)}</TableCell>
                        <TableCell align="right">
                          <Chip
                            size="small"
                            color={a.compliance_pct >= 80 ? 'success' : 'error'}
                            label={`${a.compliance_pct}%`}
                          />
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        </Grid>

        <Grid size={{ xs: 12, md: 6 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Stack direction="row" spacing={1} alignItems="center" sx={{ mb: 1 }}>
                <SecurityOutlinedIcon color="primary" fontSize="small" />
                <Typography variant="h6">Auditoría Forense (Fecha · Minuto · Segundo)</Typography>
              </Stack>
              <TableContainer tabIndex={0} role="region" aria-label="Auditoría forense" sx={{ maxHeight: 320, overflowX: 'auto' }}>
                <Table stickyHeader size="small">
                  <TableHead>
                    <TableRow>
                      <TableCell>Acción</TableCell>
                      <TableCell>Usuario</TableCell>
                      <TableCell>Fecha y Hora Exacta</TableCell>
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {(data?.audit_logs || []).map((l: any) => (
                      <TableRow key={l.id} hover>
                        <TableCell>
                          <Chip size="small" label={l.action} variant="outlined" />
                        </TableCell>
                        <TableCell>{l.user?.name || 'Sistema'}</TableCell>
                        <TableCell sx={{ fontFamily: 'monospace', fontSize: 11.5 }}>
                          {l.occurred_at ? new Date(l.occurred_at).toLocaleString('es-EC') : '—'}
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        </Grid>
      </Grid>
    </Stack>
  );
};
