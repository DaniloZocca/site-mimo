@extends('emails.layouts.master')

@section('title', "Seu pedido #{$order->order_number} foi cancelado - MIMOO LAB")

@section('preheader', "Não recebemos a confirmação do pagamento do pedido #{$order->order_number}.")

@section('content')
<table border="0" cellpadding="0" cellspacing="0" width="100%">

  <!-- Saudação e Status -->
  <tr>
    <td align="center" style="padding-bottom: 20px;">
      @include('emails.components.badge', ['type' => 'pink', 'text' => 'Pedido Cancelado'])

      <h1 style="margin: 14px 0 8px 0; font-size: 22px; font-weight: 800; color: #18181B; line-height: 1.3;">
        Seu pedido foi cancelado 🥺
      </h1>

      <p style="margin: 0; font-size: 13px; color: #52525B; line-height: 1.6; max-width: 480px;">
        Oi, {{ explode(' ', trim($order->customer_name ?: 'Cliente'))[0] }}! Seu pedido <strong style="color: #7C3AED;">#{{ $order->order_number }}</strong> foi cancelado porque não recebemos a confirmação do pagamento. Nenhuma peça foi impressa.
      </p>
    </td>
  </tr>

  <!-- Convite para um novo pedido -->
  <tr>
    <td style="padding: 16px 0;">
      <table border="0" cellpadding="0" cellspacing="0" width="100%" style="background-color: #FAF5FF; border: 2px solid #DDD6FE; border-radius: 16px;">
        <tr>
          <td style="padding: 16px 20px; font-size: 12px; color: #5B21B6; line-height: 1.6;">
            Ainda quer suas peças fofas? É só fazer um novo pedido na loja. 💜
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
          'slot' => 'Voltar para a loja ✨'
      ])
    </td>
  </tr>

  <!-- Ajuda -->
  <tr>
    <td align="center" style="padding: 8px 0 8px 0; border-top: 2px solid #F4F4F5;">
      <p style="margin: 12px 0 0 0; font-size: 11px; color: #71717A; line-height: 1.6; max-width: 480px;">
        Se você pagou e recebeu este e-mail, responda esta mensagem com o número do pedido que a gente resolve com você.
      </p>
    </td>
  </tr>

</table>
@endsection
