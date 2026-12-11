import React, { useEffect, useRef, useState } from 'react';
import {
  Alert,
  Avatar,
  Badge,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Divider,
  Grid,
  List,
  ListItemAvatar,
  ListItemButton,
  ListItemText,
  MenuItem,
  Stack,
  TextField,
  Typography,
} from '@mui/material';
import SendOutlinedIcon from '@mui/icons-material/SendOutlined';
import AddCommentOutlinedIcon from '@mui/icons-material/AddCommentOutlined';
import LockClockOutlinedIcon from '@mui/icons-material/LockClockOutlined';
import CheckCircleOutlineIcon from '@mui/icons-material/CheckCircleOutline';
import CloudDoneOutlinedIcon from '@mui/icons-material/CloudDoneOutlined';
import DoneAllIcon from '@mui/icons-material/DoneAll';
import { apiRequest, ApiResponsePayload } from '../api/client';
import { ChannelItem } from './ChannelsTab';

export const InboxTab: React.FC<{ channels: ChannelItem[] }> = ({ channels }) => {
  const [conversations, setConversations] = useState<any[]>([]);
  const [storage, setStorage] = useState<any>(null);
  const [selected, setSelected] = useState<any>(null);
  const [messages, setMessages] = useState<any[]>([]);
  const [search, setSearch] = useState('');
  const [replyType, setReplyType] = useState<'text' | 'template'>('text');
  const [replyText, setReplyText] = useState('');
  const [templateName, setTemplateName] = useState('notificacion_pedido_castor');
  const [feedback, setFeedback] = useState<ApiResponsePayload | null>(null);
  const [sending, setSending] = useState(false);

  const [newChatOpen, setNewChatOpen] = useState(false);
  const [newPhone, setNewPhone] = useState('');
  const [newName, setNewName] = useState('');
  const [newChannelId, setNewChannelId] = useState<number | ''>('');

  const bottomRef = useRef<HTMLDivElement | null>(null);

  useEffect(() => {
    if (channels.length > 0 && newChannelId === '') {
      setNewChannelId(channels[0].id);
    }
  }, [channels, newChannelId]);

  const loadConversations = async (q = search) => {
    const res = await apiRequest<any>(`/meta/inbox/conversations${q ? `?q=${encodeURIComponent(q)}` : ''}`);
    if (res.success && res.data) {
      setConversations(res.data.conversations || []);
      setStorage(res.data.storage || null);
      if (!selected && res.data.conversations?.length > 0) {
        setSelected(res.data.conversations[0]);
      }
    }
  };

  const loadMessages = async (convId: number) => {
    const res = await apiRequest<any>(`/meta/inbox/conversations/${convId}/messages`);
    if (res.success && res.data) {
      setMessages(res.data.messages || []);
      if (res.data.conversation) {
        setSelected(res.data.conversation);
        setReplyType(res.data.conversation.window_24h_open ? 'text' : 'template');
      }
    }
  };

  useEffect(() => {
    loadConversations();
    // Polling inteligente ligero cada 5s (cero RAM de WebSocket al iniciar)
    const timer = window.setInterval(() => loadConversations(), 5000);
    return () => window.clearInterval(timer);
  }, []);

  useEffect(() => {
    if (selected?.id) {
      loadMessages(selected.id);
    }
  }, [selected?.id]);

  useEffect(() => {
    bottomRef.current?.scrollIntoView({ behavior: 'smooth' });
  }, [messages.length]);

  const handleStartChat = async () => {
    if (!newChannelId || !newPhone) return;
    const res = await apiRequest<any>('/meta/inbox/start', {
      method: 'POST',
      body: JSON.stringify({
        whatsapp_channel_id: newChannelId,
        contact_phone: newPhone,
        contact_name: newName || undefined,
      }),
    });
    if (res.success && res.data) {
      setNewChatOpen(false);
      setNewPhone('');
      setNewName('');
      await loadConversations('');
      setSelected(res.data);
    } else {
      setFeedback(res);
    }
  };

  const handleReply = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!selected?.id) return;
    setSending(true);
    setFeedback(null);
    const payload =
      replyType === 'text'
        ? { type: 'text', body: replyText }
        : { type: 'template', template_name: templateName, language: 'es', parameters: [] };

    const res = await apiRequest(`/meta/inbox/conversations/${selected.id}/reply`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    setSending(false);
    setFeedback(res);
    if (res.success) {
      setReplyText('');
    }
    loadMessages(selected.id);
    loadConversations();
  };

  return (
    <Stack spacing={2.5}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5}>
        <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
          <Chip icon={<CloudDoneOutlinedIcon />} label="Texto: PostgreSQL" color="primary" size="small" />
          <Chip
            label={`Multimedia: Cloudflare R2 (${storage?.configured ? 'Conectado' : 'Listo · 10 GB gratis, $0 egress'})`}
            color="success"
            variant="outlined"
            size="small"
          />
          <Chip label="Tiempo real: Polling ligero 5s (Sin Redis)" size="small" variant="outlined" />
        </Stack>
        <Button variant="contained" startIcon={<AddCommentOutlinedIcon />} onClick={() => setNewChatOpen(true)}>
          Nuevo Chat
        </Button>
      </Stack>

      {feedback && !feedback.success && (
        <Alert severity="error" onClose={() => setFeedback(null)}>
          <strong>{feedback.error_code}:</strong> {feedback.message}
          {feedback.action_hint ? ` — ${feedback.action_hint}` : ''}
        </Alert>
      )}

      <Grid container spacing={2.5}>
        {/* Lista de conversaciones */}
        <Grid size={{ xs: 12, md: 4 }}>
          <Card sx={{ height: { xs: 'auto', md: 560 }, display: 'flex', flexDirection: 'column' }}>
            <Box sx={{ p: 2, pb: 1.5 }}>
              <TextField
                fullWidth
                placeholder="Buscar por nombre o teléfono..."
                value={search}
                onChange={(e) => {
                  setSearch(e.target.value);
                  loadConversations(e.target.value);
                }}
              />
            </Box>
            <Divider />
            <List sx={{ flex: 1, overflowY: 'auto', py: 0 }}>
              {conversations.map((c) => (
                <ListItemButton
                  key={c.id}
                  selected={selected?.id === c.id}
                  onClick={() => setSelected(c)}
                  divider
                >
                  <ListItemAvatar>
                    <Badge badgeContent={c.unread_count} color="secondary">
                      <Avatar sx={{ bgcolor: c.window_24h_open ? 'primary.main' : 'grey.500', width: 38, height: 38 }}>
                        {(c.contact_name || c.contact_phone || 'C').charAt(0).toUpperCase()}
                      </Avatar>
                    </Badge>
                  </ListItemAvatar>
                  <ListItemText
                    primary={
                      <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={1}>
                        <Typography variant="body2" fontWeight={700} noWrap>
                          {c.contact_name || c.contact_phone}
                        </Typography>
                        <Chip
                          size="small"
                          label={c.window_24h_open ? '24h OK' : 'Plantilla'}
                          color={c.window_24h_open ? 'success' : 'warning'}
                          sx={{ height: 20, fontSize: 10 }}
                        />
                      </Stack>
                    }
                    secondary={c.last_message_preview || c.contact_phone}
                    secondaryTypographyProps={{ noWrap: true, fontSize: 12 }}
                  />
                </ListItemButton>
              ))}
              {conversations.length === 0 && (
                <Box sx={{ p: 3, textAlign: 'center' }}>
                  <Typography variant="body2" color="text.secondary">
                    Sin conversaciones todavía. Crea un chat o recibe un mensaje vía Webhook.
                  </Typography>
                </Box>
              )}
            </List>
          </Card>
        </Grid>

        {/* Hilo de mensajes */}
        <Grid size={{ xs: 12, md: 8 }}>
          <Card sx={{ height: { xs: 520, md: 560 }, display: 'flex', flexDirection: 'column' }}>
            {selected ? (
              <>
                <Box sx={{ p: 2, bgcolor: '#F8FAFC', borderBottom: '1px solid rgba(15,23,42,0.08)' }}>
                  <Stack direction="row" justifyContent="space-between" alignItems="center" flexWrap="wrap" gap={1}>
                    <Stack direction="row" spacing={1.5} alignItems="center">
                      <Avatar sx={{ bgcolor: 'primary.main' }}>
                        {(selected.contact_name || 'C').charAt(0).toUpperCase()}
                      </Avatar>
                      <Box>
                        <Typography variant="subtitle1" fontWeight={700} lineHeight={1.2}>
                          {selected.contact_name || selected.contact_phone}
                        </Typography>
                        <Typography variant="caption" color="text.secondary">
                          +{selected.contact_phone} · {selected.channel?.business_name}
                        </Typography>
                      </Box>
                    </Stack>
                    <Chip
                      icon={selected.window_24h_open ? <CheckCircleOutlineIcon /> : <LockClockOutlinedIcon />}
                      label={selected.window_24h_open ? 'Ventana 24h Abierta (Texto libre)' : 'Ventana 24h Cerrada (Solo Plantilla)'}
                      color={selected.window_24h_open ? 'success' : 'warning'}
                      size="small"
                    />
                  </Stack>
                </Box>

                {/* Mensajes */}
                <Box
                  sx={{
                    flex: 1,
                    overflowY: 'auto',
                    p: 2.5,
                    bgcolor: '#ECE5DD',
                    display: 'flex',
                    flexDirection: 'column',
                    gap: 1.5,
                  }}
                >
                  {messages.map((m) => {
                    const isOut = m.direction === 'outbound';
                    return (
                      <Box
                        key={m.id}
                        sx={{
                          alignSelf: isOut ? 'flex-end' : 'flex-start',
                          maxWidth: '82%',
                          bgcolor: isOut ? '#DCF8C6' : '#FFFFFF',
                          borderRadius: isOut ? '14px 0 14px 14px' : '0 14px 14px 14px',
                          px: 2,
                          py: 1.25,
                          boxShadow: '0 1px 3px rgba(0,0,0,0.08)',
                        }}
                      >
                        {m.media_r2_key && (
                          <Chip
                            size="small"
                            label={`Adjunto R2 (${m.media_mime || m.type})`}
                            color="primary"
                            variant="outlined"
                            sx={{ mb: 0.75 }}
                          />
                        )}
                        <Typography variant="body2" sx={{ whiteSpace: 'pre-wrap' }}>
                          {m.body}
                        </Typography>
                        <Stack direction="row" spacing={0.5} justifyContent="flex-end" alignItems="center" sx={{ mt: 0.5 }}>
                          <Typography variant="caption" color={m.delivery_status === 'failed' ? 'error' : 'text.secondary'} fontSize={10.5}>
                            {m.delivery_status === 'failed' ? `Fallido (${m.error_code})` : m.delivery_status}
                          </Typography>
                          {isOut && m.delivery_status !== 'failed' && (
                            <DoneAllIcon sx={{ fontSize: 13, color: m.delivery_status === 'read' ? '#0284C7' : '#64748B' }} />
                          )}
                        </Stack>
                      </Box>
                    );
                  })}
                  <div ref={bottomRef} />
                </Box>

                {/* Barra de respuesta */}
                <Box component="form" onSubmit={handleReply} sx={{ p: 1.75, bgcolor: '#FFFFFF', borderTop: '1px solid rgba(15,23,42,0.08)' }}>
                  <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.25} alignItems="stretch">
                    <TextField
                      select
                      value={replyType}
                      onChange={(e) => setReplyType(e.target.value as 'text' | 'template')}
                      sx={{ minWidth: 130 }}
                    >
                      <MenuItem value="text">Texto libre</MenuItem>
                      <MenuItem value="template">Plantilla</MenuItem>
                    </TextField>

                    {replyType === 'text' ? (
                      <TextField
                        fullWidth
                        placeholder="Escribe un mensaje de WhatsApp..."
                        value={replyText}
                        onChange={(e) => setReplyText(e.target.value)}
                        required
                      />
                    ) : (
                      <TextField
                        fullWidth
                        placeholder="Nombre exacto de plantilla aprobada (ej. menu_castor_directo_v2)"
                        value={templateName}
                        onChange={(e) => setTemplateName(e.target.value)}
                        required
                      />
                    )}

                    <Button type="submit" variant="contained" endIcon={<SendOutlinedIcon />} disabled={sending}>
                      {sending ? '...' : 'Enviar'}
                    </Button>
                  </Stack>
                </Box>
              </>
            ) : (
              <CardContent sx={{ m: 'auto', textAlign: 'center' }}>
                <Typography color="text.secondary">Selecciona una conversación para ver su historial.</Typography>
              </CardContent>
            )}
          </Card>
        </Grid>
      </Grid>

      {/* Modal Nuevo Chat */}
      <Dialog open={newChatOpen} onClose={() => setNewChatOpen(false)} fullWidth maxWidth="xs">
        <DialogTitle>Iniciar Nueva Conversación</DialogTitle>
        <DialogContent>
          <Stack spacing={2} sx={{ mt: 1 }}>
            <TextField
              select
              label="Canal de WhatsApp"
              value={newChannelId}
              onChange={(e) => setNewChannelId(Number(e.target.value))}
              fullWidth
            >
              {channels.map((c) => (
                <MenuItem key={c.id} value={c.id}>
                  {c.business_name} ({c.connection_type})
                </MenuItem>
              ))}
            </TextField>
            <TextField
              label="Teléfono (ej. 593984407038)"
              value={newPhone}
              onChange={(e) => setNewPhone(e.target.value)}
              required
              fullWidth
            />
            <TextField
              label="Nombre del contacto"
              value={newName}
              onChange={(e) => setNewName(e.target.value)}
              fullWidth
            />
          </Stack>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2 }}>
          <Button onClick={() => setNewChatOpen(false)}>Cancelar</Button>
          <Button variant="contained" onClick={handleStartChat}>
            Crear Chat
          </Button>
        </DialogActions>
      </Dialog>
    </Stack>
  );
};
