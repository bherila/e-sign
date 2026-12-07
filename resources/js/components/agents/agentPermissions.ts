/**
 * One person's agent permissions in one workspace, as the server sends them (issue #249): the
 * ceilings an owner or administrator sets on the members page, the person's own choices from the
 * Connected agents page, and what applies, which is both together.
 */
export interface AgentPermissions {
  connectCeiling: boolean;
  connectChoice: boolean;
  sendCeiling: boolean;
  sendChoice: boolean;
  mayConnect: boolean;
  maySend: boolean;
}
