import React, { useEffect, useState } from 'react';
import {
  Alert,
  AlertTitle,
  Avatar,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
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
  Tooltip,
  Typography,
} from '@mui/material';
import PublishOutlinedIcon from '@mui/icons-material/PublishOutlined';
import SyncOutlinedIcon from '@mui/icons-material/SyncOutlined';
import SaveOutlinedIcon from '@mui/icons-material/SaveOutlined';
import EditOutlinedIcon from '@mui/icons-material/EditOutlined';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import VerifiedIcon from '@mui/icons-material/Verified';
import DoneAllIcon from '@mui/icons-material/DoneAll';
import { apiRequest, ApiResponsePayload } from '../api/client';
import { ChannelItem } from './ChannelsTab';

interface TemplateItem {
  id: number;
  name: string;
  category: string;
  language: string;
  status: string;
  meta_template_id: string | null;
  rejection_reason: string | null;
  components_json: any[];
}

export const TemplatesTab: React.FC<{ channels: ChannelItem[] }> = ({ channels }) => {
  const [templates, setTemplates] = useState<TemplateItem[]>([]);
  const [channelId, setChannelId] = useState<number | ''>('');
  const [name, setName] = useState('notificacion_pedido_castor');
  const [category, setCategory] = useState('UTILITY');
  const [language, setLanguage] = useState('es');
  const [headerText, setHeaderText] = useState('Ferretería Castor');
  const [bodyText, setBodyText] = useState(
    'Hola {{1}}, tu pedido #{{2}} ha sido confirmado y está listo para despacho.'
  );
  const [footerText, setFooterText] = useState('Gracias por confiar en nosotros');
  const [examplesText, setExamplesText] = useState('Kevin, ORD-2026-01');
  const [feedback, setFeedback] = useState<ApiResponsePayload | null>(null);
  const [busy, setBusy] = useState(false);
  const [editTarget, setEditTarget] = useState<TemplateItem | null>(null);
  const [editBody, setEditBody] = useState('');
  const [editCategory, setEditCategory] = useState('UTILITY');
  const [deleteTarget, setDeleteTarget] = useState<TemplateItem | null>(null);

  useEffect(() => {
    if (channels.length > 0 && channelId === '') {
      setChannelId(channels[0].id);
    }
  }, [channels, channelId]);

  const loadTemplates = async () => {
    const res = await apiRequest<TemplateItem[]>('/meta/templates');
    if (res.success && Array.isArray(res.data)) {
      setTemplates(res.data);
    }
  };

  useEffect(() => {
    loadTemplates();
  }, []);

  const handleCreate = async (publishNow: boolean) => {
    if (!channelId) return;
    setBusy(true);
    setFeedback(null);
    const bodyExamples = examplesText
      .split(',')
      .map((s) => s.trim())
      .filter(Boolean);

    const res = await apiRequest('/meta/templates', {
      method: 'POST',
      body: JSON.stringify({
        whatsapp_channel_id: channelId,
        name: name.toLowerCase().replace(/[^a-z0-9_]/g, '_'),
        category,
        language,
        header_text: headerText || null,
        body_text: bodyText,
        body_examples: bodyExamples,
        footer_text: footerText || null,
        publish_now: publishNow,
      }),
    });
    setBusy(false);
    setFeedback(res);
    if (res.success) {
      loadTemplates();
    }
  };

  const handlePublishExisting = async (id: number) => {
    setBusy(true);
    setFeedback(null);
    const res = await apiRequest(`/meta/templates/${id}/publish`, { method: 'POST' });
    setBusy(false);
    setFeedback(res);
    if (res.success) {
      loadTemplates();
    }
  };

  const handleSync = async () => {
    setBusy(true);
    setFeedback(null);
    const res = await apiRequest('/meta/templates/sync', {
      method: 'POST',
      body: JSON.stringify({ channel_id: channelId || undefined }),
    });
    setBusy(false);
    setFeedback(res);
    if (res.success) {
      loadTemplates();
    }
  };

  const openEdit = (tpl: TemplateItem) => {
    const bodyComp = (tpl.components_json || []).find((c: any) => c.type === 'BODY');
    setEditTarget(tpl);
    setEditBody(bodyComp?.text || '');
    setEditCategory(tpl.category || 'UTILITY');
  };

  const handleSaveEdit = async () => {
    if (!editTarget) return;
    setBusy(true);
    setFeedback(null);
    const res = await apiRequest(`/meta/templates/${editTarget.id}`, {
      method: 'PUT',
      body: JSON.stringify({
        category: editCategory,
        body_text: editBody,
        sync_meta: Boolean(editTarget.meta_template_id),
      }),
    });
    setBusy(false);
    setFeedback(res);
    if (res.success) {
      setEditTarget(null);
      loadTemplates();
    }
  };

  const handleConfirmDelete = async () => {
    if (!deleteTarget) return;
    setBusy(true);
    setFeedback(null);
    const res = await apiRequest(`/meta/templates/${deleteTarget.id}`, {
      method: 'DELETE',
      body: JSON.stringify({ delete_from_meta: true, force_local: true }),
    });
    setBusy(false);
    setFeedback(res);
    setDeleteTarget(null);
    if (res.success) {
      loadTemplates();
    }
  };

  const statusColor = (status: string): 'success' | 'warning' | 'error' | 'default' => {
    if (status === 'APPROVED') return 'success';
    if (status === 'PENDING') return 'warning';
    if (status === 'REJECTED') return 'error';
    return 'default';
  };

  // Reemplazo visual en vivo de {{1}}, {{2}} con los ejemplos ingresados
  const previewBody = examplesText
    .split(',')
    .map((s) => s.trim())
    .reduce((acc, ex, idx) => (ex ? acc.replaceAll(`{{${idx + 1}}}`, ex) : acc), bodyText);

  return (
    <Stack spacing={3}>
      {feedback && (
        <Alert severity={feedback.success ? 'success' : 'error'} sx={{ borderRadius: 3 }}>
          <AlertTitle>
            {feedback.success
              ? `Listo (${feedback.duration_ms ?? 0} ms)`
              : `Error ${feedback.error_code} · Origen: ${feedback.source}`}
          </AlertTitle>
          {feedback.message}
          {feedback.action_hint && (
            <Typography variant="caption" display="block" sx={{ mt: 0.5, fontWeight: 600 }}>
              Acción recomendada: {feedback.action_hint}
            </Typography>
          )}
        </Alert>
      )}

      <Grid container spacing={3}>
        <Grid size={{ xs: 12, lg: 7 }}>
          <Card>
            <CardContent sx={{ p: { xs: 2.5, sm: 3 } }}>
              <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 2 }}>
                <Box>
                  <Typography variant="h6">Estudio de Plantillas WhatsApp</Typography>
                  <Typography variant="caption" color="text.secondary">
                    Crea borradores o publica directo a Meta Graph API (Video 2 App Review)
                  </Typography>
                </Box>
                <Chip label={category} color="primary" size="small" variant="outlined" />
              </Stack>

              <Stack spacing={2}>
                <Grid container spacing={2}>
                  <Grid size={{ xs: 12, sm: 6 }}>
                    <TextField
                      select
                      label="Canal WhatsApp"
                      value={channelId}
                      onChange={(e) => setChannelId(Number(e.target.value))}
                      fullWidth
                    >
                      {channels.map((c) => (
                        <MenuItem key={c.id} value={c.id}>
                          {c.business_name} ({c.connection_type})
                        </MenuItem>
                      ))}
                    </TextField>
                  </Grid>
                  <Grid size={{ xs: 12, sm: 6 }}>
                    <TextField
                      label="Nombre técnico (minúsculas y _)"
                      value={name}
                      onChange={(e) => setName(e.target.value)}
                      fullWidth
                    />
                  </Grid>
                  <Grid size={{ xs: 12, sm: 6 }}>
                    <TextField
                      select
                      label="Categoría Meta"
                      value={category}
                      onChange={(e) => setCategory(e.target.value)}
                      fullWidth
                    >
                      <MenuItem value="UTILITY">UTILITY (Transaccional / Pedidos)</MenuItem>
                      <MenuItem value="MARKETING">MARKETING (Promociones)</MenuItem>
                      <MenuItem value="AUTHENTICATION">AUTHENTICATION (Códigos OTP)</MenuItem>
                    </TextField>
                  </Grid>
                  <Grid size={{ xs: 12, sm: 6 }}>
                    <TextField
                      select
                      label="Idioma"
                      value={language}
                      onChange={(e) => setLanguage(e.target.value)}
                      fullWidth
                    >
                      <MenuItem value="es">Español (es)</MenuItem>
                      <MenuItem value="es_MX">Español México (es_MX)</MenuItem>
                      <MenuItem value="en_US">English US (en_US)</MenuItem>
                    </TextField>
                  </Grid>
                </Grid>

                <TextField
                  label="Encabezado (Header opcional)"
                  value={headerText}
                  onChange={(e) => setHeaderText(e.target.value)}
                  fullWidth
                />
                <TextField
                  label="Cuerpo del mensaje (usa {{1}}, {{2}} para variables)"
                  value={bodyText}
                  onChange={(e) => setBodyText(e.target.value)}
                  multiline
                  rows={3}
                  fullWidth
                />
                <TextField
                  label="Ejemplos de variables (separados por coma)"
                  value={examplesText}
                  onChange={(e) => setExamplesText(e.target.value)}
                  helperText="Meta exige ejemplos reales si el cuerpo tiene variables {{1}}, {{2}}."
                  fullWidth
                />
                <TextField
                  label="Pie de mensaje (Footer opcional)"
                  value={footerText}
                  onChange={(e) => setFooterText(e.target.value)}
                  fullWidth
                />

                <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} sx={{ pt: 0.5 }}>
                  <Button
                    variant="outlined"
                    startIcon={<SaveOutlinedIcon />}
                    disabled={busy || !channelId}
                    onClick={() => handleCreate(false)}
                    fullWidth
                  >
                    Guardar Borrador
                  </Button>
                  <Button
                    variant="contained"
                    startIcon={<PublishOutlinedIcon />}
                    disabled={busy || !channelId}
                    onClick={() => handleCreate(true)}
                    fullWidth
                  >
                    Publicar a Meta
                  </Button>
                </Stack>
              </Stack>
            </CardContent>
          </Card>
        </Grid>

        {/* Realistic WhatsApp Phone Mockup Preview */}
        <Grid size={{ xs: 12, lg: 5 }}>
          <Card
            sx={{
              height: '100%',
              display: 'flex',
              flexDirection: 'column',
              overflow: 'hidden',
              border: '6px solid #0F172A',
              borderRadius: 5,
            }}
          >
            {/* WhatsApp Top Bar */}
            <Box sx={{ bgcolor: '#075E54', color: '#FFFFFF', px: 2, py: 1.5 }}>
              <Stack direction="row" spacing={1.5} alignItems="center">
                <Avatar sx={{ width: 34, height: 34, bgcolor: '#128C7E', fontSize: 14, fontWeight: 800 }}>FC</Avatar>
                <Box sx={{ minWidth: 0, flex: 1 }}>
                  <Stack direction="row" spacing={0.5} alignItems="center">
                    <Typography variant="subtitle2" fontWeight={700} noWrap>
                      Ferretería Castor
                    </Typography>
                    <VerifiedIcon sx={{ fontSize: 15, color: '#25D366' }} />
                  </Stack>
                  <Typography variant="caption" sx={{ color: 'rgba(255,255,255,0.78)' }}>
                    Cuenta oficial de empresa
                  </Typography>
                </Box>
              </Stack>
            </Box>

            {/* Chat Canvas */}
            <Box
              sx={{
                flex: 1,
                p: 2.5,
                bgcolor: '#ECE5DD',
                backgroundImage:
                  'radial-gradient(rgba(7, 94, 84, 0.06) 1px, transparent 1px)',
                backgroundSize: '16px 16px',
              }}
            >
              <Box
                sx={{
                  bgcolor: '#FFFFFF',
                  borderRadius: '0 14px 14px 14px',
                  p: 2,
                  boxShadow: '0 2px 8px rgba(15, 23, 42, 0.08)',
                  maxWidth: '94%',
                }}
              >
                {headerText && (
                  <Typography variant="subtitle2" fontWeight={700} sx={{ mb: 0.75, color: '#0F172A' }}>
                    {headerText}
                  </Typography>
                )}
                <Typography variant="body2" sx={{ whiteSpace: 'pre-wrap', color: '#1E293B', lineHeight: 1.5 }}>
                  {previewBody}
                </Typography>
                {footerText && (
                  <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 1 }}>
                    {footerText}
                  </Typography>
                )}
                <Stack direction="row" spacing={0.5} justifyContent="flex-end" alignItems="center" sx={{ mt: 0.75 }}>
                  <Typography variant="caption" color="text.secondary" fontSize={11}>
                    19:30
                  </Typography>
                  <DoneAllIcon sx={{ fontSize: 14, color: '#38BDF8' }} />
                </Stack>
              </Box>
            </Box>
          </Card>
        </Grid>
      </Grid>

      <Card>
        <CardContent sx={{ p: { xs: 2, sm: 3 } }}>
          <Stack
            direction={{ xs: 'column', sm: 'row' }}
            justifyContent="space-between"
            alignItems={{ sm: 'center' }}
            spacing={1.5}
            sx={{ mb: 2 }}
          >
            <Typography variant="h6">Plantillas Registradas ({templates.length})</Typography>
            <Button
              variant="outlined"
              startIcon={<SyncOutlinedIcon />}
              onClick={handleSync}
              disabled={busy || !channelId}
            >
              Sincronizar en vivo con Meta
            </Button>
          </Stack>
          <TableContainer
            tabIndex={0}
            role="region"
            aria-label="Tabla de plantillas de WhatsApp"
            sx={{ maxHeight: 380, overflowX: 'auto' }}
          >
            <Table stickyHeader size="small">
              <TableHead>
                <TableRow>
                  <TableCell>Nombre</TableCell>
                  <TableCell>Categoría</TableCell>
                  <TableCell>Idioma</TableCell>
                  <TableCell>Estado Meta</TableCell>
                  <TableCell>Acción</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {templates.map((tpl) => (
                  <TableRow key={tpl.id} hover>
                    <TableCell>
                      <Typography variant="body2" fontWeight={600}>
                        {tpl.name}
                      </Typography>
                      {tpl.rejection_reason && (
                        <Typography variant="caption" color="error">
                          Motivo rechazo: {tpl.rejection_reason}
                        </Typography>
                      )}
                    </TableCell>
                    <TableCell>{tpl.category}</TableCell>
                    <TableCell>{tpl.language}</TableCell>
                    <TableCell>
                      <Chip size="small" color={statusColor(tpl.status)} label={tpl.status} />
                    </TableCell>
                    <TableCell>
                      <Stack direction="row" spacing={0.5} alignItems="center">
                        {tpl.status === 'DRAFT' && (
                          <Button
                            size="small"
                            variant="contained"
                            onClick={() => handlePublishExisting(tpl.id)}
                            disabled={busy}
                          >
                            Publicar
                          </Button>
                        )}
                        <Tooltip title="Editar plantilla">
                          <IconButton size="small" aria-label={`Editar ${tpl.name}`} onClick={() => openEdit(tpl)}>
                            <EditOutlinedIcon fontSize="small" />
                          </IconButton>
                        </Tooltip>
                        <Tooltip title="Eliminar plantilla">
                          <IconButton
                            size="small"
                            color="error"
                            aria-label={`Eliminar ${tpl.name}`}
                            onClick={() => setDeleteTarget(tpl)}
                          >
                            <DeleteOutlineIcon fontSize="small" />
                          </IconButton>
                        </Tooltip>
                      </Stack>
                    </TableCell>
                  </TableRow>
                ))}
                {templates.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={5} align="center" sx={{ py: 3 }}>
                      Haz clic en &quot;Sincronizar en vivo con Meta&quot; o crea tu primera plantilla arriba.
                    </TableCell>
                  </TableRow>
                )}
              </TableBody>
            </Table>
          </TableContainer>
        </CardContent>
      </Card>

      {/* Modal Editar Plantilla */}
      <Dialog open={Boolean(editTarget)} onClose={() => setEditTarget(null)} fullWidth maxWidth="sm">
        <DialogTitle>Editar Plantilla: {editTarget?.name}</DialogTitle>
        <DialogContent>
          <Stack spacing={2} sx={{ mt: 1 }}>
            <TextField
              select
              label="Categoría"
              value={editCategory}
              onChange={(e) => setEditCategory(e.target.value)}
              fullWidth
            >
              <MenuItem value="UTILITY">UTILITY</MenuItem>
              <MenuItem value="MARKETING">MARKETING</MenuItem>
              <MenuItem value="AUTHENTICATION">AUTHENTICATION</MenuItem>
            </TextField>
            <TextField
              label="Cuerpo de la plantilla"
              value={editBody}
              onChange={(e) => setEditBody(e.target.value)}
              multiline
              rows={4}
              fullWidth
            />
          </Stack>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2 }}>
          <Button onClick={() => setEditTarget(null)}>Cancelar</Button>
          <Button variant="contained" onClick={handleSaveEdit} disabled={busy}>
            Guardar Cambios
          </Button>
        </DialogActions>
      </Dialog>

      {/* Modal Confirmar Eliminación */}
      <Dialog open={Boolean(deleteTarget)} onClose={() => setDeleteTarget(null)} fullWidth maxWidth="xs">
        <DialogTitle>Eliminar Plantilla</DialogTitle>
        <DialogContent>
          <Typography variant="body2">
            ¿Seguro que deseas eliminar la plantilla <strong>{deleteTarget?.name}</strong>? Si estaba publicada en
            Meta, también se enviará la solicitud de borrado a Meta Graph API.
          </Typography>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2 }}>
          <Button onClick={() => setDeleteTarget(null)}>Cancelar</Button>
          <Button variant="contained" color="error" onClick={handleConfirmDelete} disabled={busy}>
            Sí, Eliminar
          </Button>
        </DialogActions>
      </Dialog>
    </Stack>
  );
};
