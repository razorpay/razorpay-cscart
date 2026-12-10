<?php 
use Tygh\Registry;
use Razorpay\Api\Api;
require_once Registry::get('config.dir.payments') .'razorpay/razorpay-sdk/Razorpay.php';
require_once Registry::get('config.dir.payments') .'razorpay/razorpay_common.inc';

if ($_REQUEST['dispatch'] == 'razorpay.manage')
{
   if ($_SERVER['REQUEST_METHOD'] === 'POST')
   {
      // This controller is not registered in CS-Cart's admin permission schema, so the
      // dispatcher authorises it for every admin account (admin schema allows controllers
      // it does not list). Require the same privilege CS-Cart enforces on its own payment
      // configuration, before reading any submitted value. (STRIX-14686)
      if (fn_check_permissions('payments', 'manage', 'admin', 'POST', $_REQUEST) === false)
      {
         return array(CONTROLLER_STATUS_DENIED);
      }

      $keyId = $_REQUEST['keyid'];
      $keySecret = $_REQUEST['keysecret'];
      $webhookUrl = "http".(isset($_SERVER['HTTPS']) and $_SERVER['HTTPS'] === 'on'? "s": "") 
                     ."://$_SERVER[HTTP_HOST]"
                     ."/cscart/index.php?dispatch=payment_notification.rzp_webhook&payment=razorpay";

      // Only the payment method being edited, and only if this admin may edit it.
      // A method that is not saved yet has no id: its params are stored by the
      // regular payment save, and checkout registers its webhook.
      $paymentId = isset($_REQUEST['payment_id']) ? (int) $_REQUEST['payment_id'] : 0;
      if (fn_rzp_can_manage_payment($paymentId) === false)
      {
         exit;
      }

      //If webhook_secret not set in db(for any reason), add it through the backend
      $processorParamsDb = fn_rzp_get_payment_processor_params($paymentId);
      if (empty($processorParamsDb) === false)
      {
         if (empty($processorParamsDb['webhook_secret']) === false)
         {
            $webhookSecret = $processorParamsDb['webhook_secret'];  
         }
         else
         {
            $webhookSecret = generateSecret();
         }
      }
      else
      {
         $webhookSecret = generateSecret();
      }
      $webhookExist = false;
      $enabled = 'on';
      
      $processorParamsFormData = array (
         'key_id' => $keyId,
         'key_secret' => $keySecret,
         'currency' => '',
         'iframe_mode' => '',
         'enabled_webhook' => $enabled,
         'webhook_url' => $webhookUrl,
         'webhook_secret' => $webhookSecret,
         'webhook_flag' => time(),
      );
   
      $supportedWebhookEvents  = array(
         'payment.authorized',
         'order.paid'
      );
      $defaultWebhookEvents = array(
         'payment.authorized' => true,
         'order.paid'         => true
      );
      $domain = parse_url($webhookUrl, PHP_URL_HOST);
      $domain_ip = gethostbyname($domain);
   
      if (!filter_var($domain_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))
      {
            die;
      }
      $api = new Api($keyId, $keySecret);
      $skip = 0;
      $count = 10;
         do {
            $webhook = $api->request->request("GET", "webhooks?count=".$count."&skip=".$skip);
            $skip += 10;
            if ($webhook['count'] > 0)
            {
               foreach ($webhook['items'] as $key => $value)
               {  
                  if ($value['url'] === $webhookUrl)
                  { 
                        foreach ($value['events'] as $evntkey => $evntval)
                        {
                           if (($evntval == 1) and  
                              (in_array($evntkey, $supportedWebhookEvents) === true))
                           {
                              $defaultWebhookEvents[$evntkey] =  true;
                           }
                        }
                        $webhookExist  = true;
                        $webhookId     = $value['id'];
                  }    
               }
            }  
         } while ( $webhook['count'] >= 10);
      

         $data = [
            'url'    => $webhookUrl,
            'active' => $enabled,
            'events' => $defaultWebhookEvents,
            'secret' => $webhookSecret,
         ];

         if ($webhookExist)
         {
            $api->request->request('PUT', "webhooks/".$webhookId, $data);
         }
         else
         {
            $api->request->request('POST', "webhooks/", $data);
         }

         // Update processor_params in database 
         $finalProcessorParams = compareProcessorParams($processorParamsFormData, $processorParamsDb);
         fn_rzp_update_payment_processor_params($paymentId, $finalProcessorParams);
         exit;
      }
   
}

function compareProcessorParams($processorParamsForm, $processorParamsDb){
   $updatedProcessorParams = array (
      'key_id' => '',
      'key_secret' => '',
      'currency' => '',
      'iframe_mode' => '',
      'enabled_webhook' => '',
      'webhook_url' => '',
      'webhook_secret' => '',
      'webhook_flag' => '',
    );

    // Update with db values first
    foreach ($processorParamsDb as $key=>$value)
    {
       if (empty($value) === false)
       {
         $updatedProcessorParams[$key] = $value;
       }
    }

   // Update with form data, to override db values
    foreach ($processorParamsForm as $key=>$value)
    {
      if (empty($value) === false)
       {
         $updatedProcessorParams[$key] = $value;
       }
    }

    return $updatedProcessorParams;
}

function generateSecret(){
   // STRIX-14389: use the OS CSPRNG. str_shuffle() relies on the Mersenne
   // Twister, which is predictable and unfit for a webhook signing secret.
   $secret = bin2hex(random_bytes(20));

   return $secret;
}

?>