@extends('emails.layouts.master')

@section('title', "Sua peça #{$order->order_number} chegou! - MIMOO LAB")

@section('preheader', "Seu pedido #{$order->order_number} foi entregue. Esperamos que você ame!")

@section('content')
<table border="0" cellpadding="0" cellspacing="0" width="100%">

  <!-- Saudação e Status -->
  <tr>
    <td align="center" style="padding-bottom: 20px;">
      @include('emails.components.badge', ['type' => 'emerald', 'text' => 'Pedido Entregue'])

      <h1 style="margin: 14px 0 8px 0; font-size: 22px; font-weight: 800; color: #18181B; line-height: 1.3;">
        Sua peça chegou! 💜🎉
      </h1>

      <p style="margin: 0; font-size: 13px; color: #52525B; line-height: 1.6; max-width: 480px;">
        Oi, {{ explode(' ', trim($order->customer_name ?: 'Cliente'))[0] }}! Seu pedido <strong style="color: #7C3AED;">#{{ $order->order_number }}</strong> foi entregue. Esperamos que você ame suas peças!
      </p>
    </td>
  </tr>

  <!-- Ajuda -->
  <tr>
    <td style="padding: 16px 0;">
      <table border="0" cellpadding="0" cellspacing="0" width="100%" style="background-color: #ECFDF5; border: 2px solid #A7F3D0; border-radius: 16px;">
        <tr>
          <td style="padding: 16px 20px; font-size: 12px; color: #065F46; line-height: 1.6;">
            Se alguma coisa não chegou certinha, responda este e-mail com fotos que a gente te ajuda.
          </td>
        </tr>
      </table>
    </td>
  </tr>

  <!-- Botão para a loja -->
  <tr>
    <td align="center" style="padding: 12px 0 16px 0;">
      @include('emails.components.button', [
          'url' => $storeUrl,
          'slot' => 'Visitar a loja ✨'
      ])
    </td>
  </tr>

  <!-- Dicas de Cuidado com a Peça 3D (mesmas do e-mail de envio) -->
  <tr>
    <td style="padding: 16px 0 8px 0; border-top: 2px solid #F4F4F5;">
      <table border="0" cellpadding="0" cellspacing="0" width="100%" style="background-color: #FAF5FF; border: 1px solid #DDD6FE; border-radius: 16px; padding: 14px 18px;">
        <tr>
          <td>
            <strong style="display: block; font-size: 12px; color: #5B21B6; margin-bottom: 6px;">
              ✨ Dicas de Cuidado com sua Peça 3D:
            </strong>
            <ul style="margin: 0; padding-left: 18px; font-size: 11px; color: #6D28D9; line-height: 1.6;">
              <li>Evite exposição direta e prolongada ao sol intenso ou temperaturas acima de 55°C.</li>
              <li>Para limpeza, utilize apenas um pano macio levemente umedecido em água.</li>
            </ul>
          </td>
        </tr>
      </table>
    </td>
  </tr>

</table>
@endsection
