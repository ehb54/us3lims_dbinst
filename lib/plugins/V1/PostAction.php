<?php
namespace USLIMS\Plugin\V1;

/**
 * Plugin API v1 handler for an action the manifest declares as POST. Core calls
 * it only after the session, availability and action checks, and after the
 * form's CSRF token and any supplied origin metadata have checked out.
 */
interface PostAction
{
  /**
   * @param Context $context trusted request state supplied by core
   * @param array   $query   the request's GET parameters, without plugin and action
   * @param array   $post    the form fields, without csrf_token and operationID
   */
  public function handlePost( Context $context, array $query, array $post ): void;
}
